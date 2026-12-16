<?php

declare(strict_types=1);

namespace NeuronAI\A2A;

use Generator;
use LogicException;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\AgentRunOptions;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Agent\Interrupt\Action;
use NeuronAI\Agent\Interrupt\ApprovalRequest;
use NeuronAI\Agent\Interrupt\ApprovalTranslator;
use NeuronAI\Agent\Interrupt\ToolResultsRequest;
use NeuronAI\Chat\Enums\SourceType;
use NeuronAI\Chat\Messages\ContentBlocks\AudioContent;
use NeuronAI\Chat\Messages\ContentBlocks\ContentBlockInterface;
use NeuronAI\Chat\Messages\ContentBlocks\FileContent;
use NeuronAI\Chat\Messages\ContentBlocks\ImageContent;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Chat\Messages\ContentBlocks\VideoContent;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\InputTranslationException;
use NeuronAI\Exceptions\WorkflowRefusedException;
use NeuronAI\Workflow\Executor\ExecutionRequest;
use NeuronAI\Workflow\Interrupt\InterruptRequest;
use NeuronAI\Workflow\Streaming\Adapter\StreamAdapterInterface;
use NeuronAI\Workflow\WorkflowRunSnapshot;
use NeuronAI\Workflow\WorkflowStatus;
use NeuronCore\A2A\Contract\MessageHandlerInterface;
use NeuronCore\A2A\Enum\Role;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Exception\InvalidParamsException;
use NeuronCore\A2A\Exception\UnsupportedOperationException;
use NeuronCore\A2A\Model\File\FileWithBytes;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Part\DataPart;
use NeuronCore\A2A\Model\Part\FilePart;
use NeuronCore\A2A\Model\Part\PartInterface;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Server\RequestContext;

use function array_fill_keys;
use function array_filter;
use function array_map;
use function array_values;
use function bin2hex;
use function explode;
use function hash;
use function implode;
use function is_array;
use function is_string;
use function json_encode;
use function preg_match;
use function random_bytes;
use function strtolower;
use function trim;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Serves a Neuron agent over A2A. Each conversation (contextId) of each caller is one Neuron thread, and each task
 * one Neuron run, labelled with the task id: an answer can only approve the tools of its own task.
 */
class AgentMessageHandler implements MessageHandlerInterface
{
    /**
     * @param Agent  $agent  The app's agent, not bound to a thread, with durable stores set through setPersistence()
     *                       and setMessageStore(): each A2A request may run in another PHP process.
     * @param string $caller Who is calling, as the app authenticated them: two callers never share a conversation.
     */
    public function __construct(
        protected Agent $agent,
        protected string $caller,
    ) {
    }

    public function handle(RequestContext $context): iterable
    {
        $agent = $this->conversation($context->task->contextId);
        $isAnswer = $context->task->status->state === TaskState::INPUT_REQUIRED;
        $run = $isAnswer ? $agent->inspect() : null;
        $pending = $this->pendingActions($run, $context->task->id);

        if ($isAnswer && $pending === []) {
            yield $context->status(TaskState::CANCELED, 'This question no longer waits for an answer: the conversation moved on.');

            return;
        }

        try {
            $events = $isAnswer ? $this->resume($agent, $run, $pending, $context->message) : $this->start($agent, $context);
            $events->current();
        } catch (WorkflowRefusedException $refused) {
            throw new UnsupportedOperationException('Another message of this conversation is being answered: send yours again once it is done.', $refused);
        } catch (InputTranslationException $invalid) {
            throw new InvalidParamsException($invalid->getMessage(), $invalid);
        }

        yield $context->status(TaskState::WORKING);
        yield from $this->answer($context, $events);

        $state = $events->getReturn();

        yield $state->isInterrupted()
            ? $context->status(TaskState::INPUT_REQUIRED, $this->question($context, $state->getInterruptRequest()))
            : $context->status(TaskState::COMPLETED);
    }

    /**
     * The thread id is a hash, so any contextId a client sends makes a valid Neuron id. The handler reads plain
     * chunks, so a stream adapter the app set for its own UI is switched off, on this copy only.
     */
    protected function conversation(string $contextId): Agent
    {
        $threadId = hash('sha256', json_encode([$this->agent::class, $this->caller, $contextId], JSON_THROW_ON_ERROR));

        return $this->agent->for($threadId)->setStreamAdapter(fn (): ?StreamAdapterInterface => null);
    }

    /**
     * A paused thread is taken over, and the new message starts the turn. A pause on tool calls ends with the calls
     * canceled, without running them or calling the model. Any other pause is one A2A clients cannot answer (its
     * task failed), so the run is dropped; the chat history stays. A pause another process answered or canceled
     * since it was read is left alone: the start then begins the turn, or is refused while the thread is busy.
     * The run is started by hand to label it with the task id.
     */
    protected function start(Agent $agent, RequestContext $context): Generator
    {
        $run = $agent->inspect();

        if ($run?->status === WorkflowStatus::Suspended) {
            try {
                $this->endPause($agent, $run);
            } catch (InputTranslationException|WorkflowRefusedException) {
            }
        }

        $event = new AgentStartEvent([$this->userMessage($context->message)], new AgentRunOptions(stream: true));

        return $agent->events(ExecutionRequest::start($event, tag: $context->task->id));
    }

    protected function endPause(Agent $agent, WorkflowRunSnapshot $run): void
    {
        if ($run->interrupt instanceof ApprovalRequest || $run->interrupt instanceof ToolResultsRequest) {
            $agent->cancelToolCalls()->run();
        } else {
            $agent->abandon($run->runId, $run->executionAttempt);
        }
    }

    /**
     * Resumes the very run whose label was checked: if another message took the thread over since, Neuron refuses
     * the answer instead of applying it to the new run.
     *
     * @param Action[] $pending
     */
    protected function resume(Agent $agent, WorkflowRunSnapshot $run, array $pending, Message $answer): Generator
    {
        $decisions = (new ApprovalTranslator())->translate($this->decisions($pending, $answer), $run->interrupt);

        return $agent->events(ExecutionRequest::resume($decisions, $run->runId, $run->executionAttempt));
    }

    /**
     * The actions still waiting for a decision in the run of this task; none when the run moved on.
     *
     * @return Action[]
     */
    protected function pendingActions(?WorkflowRunSnapshot $run, string $taskId): array
    {
        if ($run?->status !== WorkflowStatus::Suspended || $run->tag !== $taskId || !$run->interrupt instanceof ApprovalRequest) {
            return [];
        }

        return $this->pending($run->interrupt);
    }

    /**
     * @return Action[]
     */
    protected function pending(ApprovalRequest $request): array
    {
        return array_values(array_filter($request->getActions(), fn (Action $action): bool => $action->isPending()));
    }

    /**
     * A data part {"decisions": {"<id>": {"decision": "approve"}}} decides each action. Otherwise the text decides
     * them all, and only a plain yes approves: any other text rejects them, and the agent reads it as the reason.
     *
     * @param Action[] $pending
     * @return array<string, string|array{string, string}>
     */
    protected function decisions(array $pending, Message $answer): array
    {
        foreach ($answer->parts as $part) {
            if ($part instanceof DataPart && is_array($part->data['decisions'] ?? null)) {
                return array_map($this->decision(...), $part->data['decisions']);
            }
        }

        $text = $this->text($answer);

        $decision = match (true) {
            $text === '' => throw new InvalidParamsException('Answer with text, or with a data part {"decisions": {"<id>": {"decision": "approve"}}}.'),
            preg_match('/^[\p{P}\s]*(approve|approved|yes|ok)[\p{P}\s]*$/iu', $text) === 1 => 'approve',
            default => ['reject', $text],
        };

        return array_fill_keys(array_map(fn (Action $action): string => $action->id, $pending), $decision);
    }

    /**
     * @return string|array{string, string}
     */
    protected function decision(mixed $decision): string|array
    {
        $choice = is_array($decision) ? $decision['decision'] ?? null : null;
        $reason = is_array($decision) ? $decision['reason'] ?? null : null;

        return match (true) {
            $choice === 'approve' && $reason === null => 'approve',
            $choice === 'reject' && $reason === null => 'reject',
            $choice === 'reject' && is_string($reason) => ['reject', $reason],
            default => throw new InvalidParamsException('Each decision must be {"decision": "approve"} or {"decision": "reject", "reason": "..."}.'),
        };
    }

    protected function text(Message $message): string
    {
        $text = '';

        foreach ($message->parts as $part) {
            if ($part instanceof TextPart) {
                $text .= "\n" . $part->text;
            }
        }

        return trim($text);
    }

    /**
     * Streams the answer as one artifact, each chunk as soon as it is written, then closes it with an empty last
     * chunk: the end is only known once the turn ends. The text of two model messages is kept apart by a blank line.
     * The events were already started, and may even be over, so they are read without rewinding.
     */
    protected function answer(RequestContext $context, Generator $events): Generator
    {
        $artifactId = bin2hex(random_bytes(16));
        $messageId = null;

        for (; $events->valid(); $events->next()) {
            $event = $events->current();

            if (!$event instanceof TextChunk) {
                continue;
            }

            $separator = $messageId !== null && $event->messageId !== $messageId ? "\n\n" : '';
            yield $context->artifact([new TextPart($separator . $event->content)], $artifactId, append: $messageId !== null);
            $messageId = $event->messageId;
        }

        if ($messageId !== null) {
            yield $context->artifact([new TextPart('')], $artifactId, append: true, lastChunk: true);
        }
    }

    protected function question(RequestContext $context, ?InterruptRequest $request): Message
    {
        if (!$request instanceof ApprovalRequest) {
            throw new LogicException('The agent waits for input A2A clients cannot give: a tool they must run (a FrontendTool), or an interrupt of its own.');
        }

        $actions = $this->pending($request);

        $lines = array_map(
            fn (Action $action): string => "- {$action->name} " . json_encode($action->inputs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                . ($action->reason === null ? '' : " ({$action->reason})"),
            $actions,
        );

        $text = "Approval needed before I go on:\n" . implode("\n", $lines)
            . "\nReply \"approve\" to go ahead. Any other reply stops it, and the agent reads your reply.";

        $data = ['approval' => ['actions' => array_map(fn (Action $action): array => [
            'id' => $action->id,
            'name' => $action->name,
            'inputs' => $action->inputs,
            'reason' => $action->reason,
        ], $actions)]];

        return new Message(bin2hex(random_bytes(16)), Role::AGENT, [new TextPart($text), new DataPart($data)], $context->task->contextId, $context->task->id);
    }

    protected function userMessage(Message $message): UserMessage
    {
        return new UserMessage(array_map($this->contentBlock(...), $message->parts));
    }

    /**
     * A file sent as a link reaches the agent as text only: some Neuron providers open links on this server, so
     * the client could make it read local files or call internal addresses.
     */
    protected function contentBlock(PartInterface $part): ContentBlockInterface
    {
        return match (true) {
            $part instanceof TextPart => new TextContent($part->text),
            $part instanceof FilePart && $part->file instanceof FileWithBytes => $this->fileContent($part, $part->file->bytes),
            $part instanceof FilePart => new TextContent($this->fileLink($part)),
            default => new TextContent(json_encode($part->toArray()['data'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
        };
    }

    protected function fileContent(FilePart $part, string $base64): ContentBlockInterface
    {
        return match (explode('/', strtolower((string) $part->mediaType))[0]) {
            'image' => new ImageContent($base64, SourceType::BASE64, $part->mediaType),
            'audio' => new AudioContent($base64, SourceType::BASE64, $part->mediaType),
            'video' => new VideoContent($base64, SourceType::BASE64, $part->mediaType),
            default => new FileContent($base64, SourceType::BASE64, $part->mediaType, $part->filename),
        };
    }

    protected function fileLink(FilePart $part): string
    {
        $details = array_filter([$part->filename, $part->mediaType]);

        return "[file not opened: {$part->file->toArray()['url']}" . ($details === [] ? '' : ' (' . implode(', ', $details) . ')') . ']';
    }
}
