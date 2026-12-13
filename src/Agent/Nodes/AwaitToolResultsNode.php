<?php

declare(strict_types=1);

namespace NeuronAI\Agent\Nodes;

use Generator;
use JsonException;
use NeuronAI\Agent\AgentResources;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\ChatHistoryHelper;
use NeuronAI\Agent\Events\AIInferenceEvent;
use NeuronAI\Agent\Events\AwaitToolResultsEvent;
use NeuronAI\Agent\Interrupt\ToolResultsRequest;
use NeuronAI\Agent\Observability\ToolCalled;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolResultChunk;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Exceptions\WorkflowException;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Interrupt\WorkflowInterrupt;
use NeuronAI\Workflow\Node;

use function array_values;
use function ksort;
use function is_string;
use function json_encode;

use const JSON_THROW_ON_ERROR;

class AwaitToolResultsNode extends Node implements AgentNodeInterface
{
    use ChatHistoryHelper;

    /**
     * @throws WorkflowInterrupt
     * @throws WorkflowException
     * @throws JsonException
     */
    public function __invoke(AwaitToolResultsEvent $event, AgentState $state, AgentResources $resources): Generator
    {
        $calls = $event->deferredCalls;
        $results = [];
        $pending = [];

        // Every resume restarts this method with an empty results array.
        // Restore results accepted on earlier resumes so a partial delivery
        // leaves only unanswered calls pending instead of requesting them all again.
        foreach ($calls as $call) {
            $id = $call->getCallId();
            $result = $this->recallMemo('result.' . $id);
            if ($result !== null) {
                $results[$id] = $result;
            } else {
                $pending[$id] = $call;
            }
        }

        $canceled = false;
        while ($pending !== [] && !$canceled) {
            $request = new ToolResultsRequest($pending, $results);
            $payload = $this->interrupt($request);
            if ($this->timedOut) {
                $this->timedOut = false;
                $payload = [];
                foreach ($pending as $call) {
                    $payload[$call->getCallId()] = ['error' => 'External tool execution timed out.'];
                }
            }

            $request->validateResults($payload ?? []);
            foreach ($payload ?? [] as $id => $result) {
                // A cancel ends the wait, but a result delivered with it still landed.
                if ($result === 'cancel') {
                    $canceled = true;
                    continue;
                }
                $results[$id] = $this->memoize('result.' . $id, fn (): array => $result);
                unset($pending[$id]);
            }
        }

        foreach ($calls as $call) {
            $result = $results[$call->getCallId()] ?? null;
            $call->setResult(match (true) {
                $result === null => $this->canceledResult($call),
                isset($result['error']) => ToolOutput::error($result['error']),
                is_string($result['result']) => $result['result'],
                default => json_encode($result['result'], JSON_THROW_ON_ERROR),
            });
            yield new ToolResultChunk($call);
            $this->emit(new ToolCalled($call));
        }

        $completed = $event->completedCalls + $calls;
        ksort($completed);

        // Memoized, so a replayed step writes the same result instead of a second one.
        $result = $this->memoize('tool.result', fn (): ToolResultMessage => new ToolResultMessage(array_values($completed)));
        $this->addToChatHistory($resources->history, $state, $result);

        // Nobody waits for the answer of a canceled turn.
        if ($canceled) {
            return new StopEvent();
        }

        $state->request->messages = [];

        return AIInferenceEvent::fromRequest($state->request);
    }

    /**
     * What the model reads on a later turn for a call whose result never came
     * because the turn was canceled: the external side may have run it.
     */
    protected function canceledResult(ToolCall $call): string|ToolOutput
    {
        return ToolOutput::error('The call was canceled before its result arrived: it may or may not have taken effect.');
    }
}
