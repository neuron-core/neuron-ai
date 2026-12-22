<?php

declare(strict_types=1);

namespace NeuronAI\Providers\Deepseek;

use NeuronAI\Agent\Middleware\ToolSearchTool;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Providers\Anthropic\Anthropic;
use NeuronAI\Tools\ToolInterface;

use function array_filter;
use function array_key_last;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function trim;

/**
 * DeepSeek's Anthropic-compatible Messages endpoint (POST {base}/messages).
 *
 * Request, stream translation and message mapping are Anthropic's; what DeepSeek
 * adds is deferred tool loading. A tool whose name is passed to withDeferredTools()
 * is declared with `defer_loading: true`, and the model can use it only after a
 * tool_search result in the history references it as a `tool_reference` block.
 * The search itself is the ToolSearchTool that ToolSearchMiddleware registers, so
 * the call recorded in the history is the only thing this provider has to replay:
 * the search is deterministic for the registered (deferred) pool.
 */
class DeepseekMessages extends Anthropic
{
    protected string $baseUri = 'https://api.deepseek.com/anthropic/v1/';

    /** @var string[] names of the tools declared with defer_loading */
    protected array $deferredTools = [];

    /**
     * @param string[] $names
     */
    public function withDeferredTools(array $names): static
    {
        $this->deferredTools = array_values(array_unique($names));

        return $this;
    }

    /**
     * @param Message[] $messages
     * @return array<string, mixed>
     */
    protected function requestBody(array $messages, bool $stream = false): array
    {
        $body = parent::requestBody($messages, $stream);

        if ($this->deferredTools === []) {
            return $body;
        }

        if (isset($body['tools']) && is_array($body['tools'])) {
            $body['tools'] = $this->markDeferredTools($body['tools']);
        }

        $queries = $this->searchQueries($messages);
        if ($queries !== [] && isset($body['messages']) && is_array($body['messages'])) {
            $body['messages'] = $this->referenceLoadedTools($body['messages'], $queries);
        }

        return $body;
    }

    /**
     * DeepSeek refuses a request where every declared tool is deferred, so the
     * last one stays resident.
     *
     * @param array<int, array<string, mixed>> $tools
     * @return array<int, array<string, mixed>>
     */
    protected function markDeferredTools(array $tools): array
    {
        $deferred = 0;

        foreach ($tools as $index => $tool) {
            $name = is_array($tool) ? ($tool['name'] ?? null) : null;
            if (is_string($name) && in_array($name, $this->deferredTools, true)) {
                $tools[$index]['defer_loading'] = true;
                $deferred++;
            }
        }

        if ($deferred > 0 && $deferred === count($tools)) {
            unset($tools[array_key_last($tools)]['defer_loading']);
        }

        return $tools;
    }

    /**
     * The tool_search calls of the conversation, by call id.
     *
     * @param Message[] $messages
     * @return array<string, string>
     */
    protected function searchQueries(array $messages): array
    {
        $toolSearch = $this->toolSearchName();
        $queries = [];

        foreach ($messages as $message) {
            if (!$message instanceof ToolCallMessage) {
                continue;
            }

            foreach ($message->getToolCalls() as $call) {
                if ($call->getName() !== $toolSearch) {
                    continue;
                }

                $query = $call->getInputs()['query'] ?? null;
                if (is_string($query) && trim($query) !== '') {
                    $queries[(string) $call->getCallId()] = $query;
                }
            }
        }

        return $queries;
    }

    /**
     * A tool_search result loads the tools it matched: sent as tool_reference
     * blocks, they are what makes a deferred tool callable in the next step.
     *
     * @param array<int, array<string, mixed>> $mapped
     * @param array<string, string> $queries
     * @return array<int, array<string, mixed>>
     */
    protected function referenceLoadedTools(array $mapped, array $queries): array
    {
        $finder = new ToolSearchTool($this->deferredPool());

        foreach ($mapped as $messageIndex => $message) {
            foreach ($message['content'] ?? [] as $blockIndex => $block) {
                if (($block['type'] ?? null) !== 'tool_result') {
                    continue;
                }

                $query = $queries[(string) ($block['tool_use_id'] ?? '')] ?? null;
                if ($query === null) {
                    continue;
                }

                $references = array_map(
                    static fn (ToolInterface $tool): array => [
                        'type' => 'tool_reference',
                        'tool_name' => $tool->getName(),
                    ],
                    $finder->search($query),
                );

                if ($references !== []) {
                    $mapped[$messageIndex]['content'][$blockIndex]['content'] = $references;
                }
            }
        }

        return $mapped;
    }

    /**
     * @return ToolInterface[]
     */
    protected function deferredPool(): array
    {
        return array_values(array_filter(
            $this->tools,
            fn (mixed $tool): bool => $tool instanceof ToolInterface
                && in_array($tool->getName(), $this->deferredTools, true),
        ));
    }

    protected function toolSearchName(): string
    {
        return (new ToolSearchTool([]))->getName();
    }
}
