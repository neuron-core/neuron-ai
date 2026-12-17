<?php

declare(strict_types=1);

namespace NeuronAI\Agent\Nodes;

use Closure;
use Generator;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Observability\ToolCalled;
use NeuronAI\Agent\Observability\ToolCalling;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolCallChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolResultChunk;
use NeuronAI\Exceptions\ToolException;
use NeuronAI\Exceptions\ToolRunsExceededException;
use NeuronAI\Tools\ApprovalState;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolInterface;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolRegistry;
use Spatie\Fork\Fork;
use Throwable;

use function array_diff_key;
use function array_values;
use function class_exists;
use function count;
use function function_exists;
use function is_array;
use function ksort;
use function pcntl_async_signals;
use function pcntl_signal;
use function pcntl_signal_get_handler;
use function serialize;
use function unserialize;
use function array_keys;

use const SIGINT;
use const SIGQUIT;
use const SIGTERM;

class ParallelToolNode extends ToolNode
{
    protected ?Closure $beforeChild;

    protected ?Closure $afterChild;

    public function __construct(
        int $maxRuns = 10,
        ?callable $errorHandler = null,
        ?callable $beforeChild = null,
        ?callable $afterChild = null,
    ) {
        parent::__construct($maxRuns, $errorHandler);

        $this->beforeChild = $beforeChild !== null
            ? Closure::fromCallable($beforeChild)
            : null;
        $this->afterChild = $afterChild !== null
            ? Closure::fromCallable($afterChild)
            : null;
    }

    /**
     * Earlier releases recorded a forked batch whole: such a batch settles from
     * its record wherever the turn recovers, forking or not.
     *
     * @param array<int, ToolCall> $calls
     * @param string $messageId The ToolCallMessage holding the calls, carried by their chunks.
     * @return Generator<int, ToolCallChunk|ToolResultChunk, mixed, array<int, ToolCall>>
     * @throws ToolException
     * @throws ToolRunsExceededException
     * @throws Throwable
     */
    protected function executeLocalTools(array $calls, string $messageId, AgentState $state, ToolRegistry $tools): Generator
    {
        $recordedBatch = $this->recallMemo('parallel.tools') !== null
            || $this->recallMemo('parallel.tools.started') === true;

        // Sequential fallbacks: forking unavailable (Windows, or the pcntl functions
        // PHP-FPM disables on Debian and Ubuntu), no posix_kill (spatie/fork then
        // ends a child with exit(), which destroys the connections it inherited and
        // closes them for the parent too), spatie/fork not installed, or a single
        // call not worth forking for.
        if (!$recordedBatch && !function_exists('pcntl_fork')) {
            return yield from parent::executeLocalTools($calls, $messageId, $state, $tools);
        }

        if (!$recordedBatch && !function_exists('posix_kill')) {
            return yield from parent::executeLocalTools($calls, $messageId, $state, $tools);
        }

        if (!$recordedBatch && !class_exists(Fork::class)) {
            return yield from parent::executeLocalTools($calls, $messageId, $state, $tools);
        }

        $calls = array_diff_key($calls, $this->filterDeferredCalls($calls));

        if (!$recordedBatch && count($calls) <= 1) {
            return yield from parent::executeLocalTools($calls, $messageId, $state, $tools);
        }

        // Only runnable calls enter the concurrent batch; rejected calls
        // already carry their rejection result and keep their original
        // positions in the result message.
        $rejectedCalls = [];
        $runnable = [];
        foreach ($calls as $index => $call) {
            if ($call->getApprovalState() === ApprovalState::Rejected) {
                $rejectedCalls[$index] = $call;
            } else {
                $runnable[$index] = $call;
            }
        }

        // Tool-call signals go out up-front for ALL calls: pure stream
        // artifacts, safe to re-emit when the node replays.
        foreach ($calls as $call) {
            $this->emit(new ToolCalling($call, true));

            yield new ToolCallChunk($messageId, $call);
        }

        $executedCalls = $rejectedCalls;

        // Restore accounting even when the batch's execution results are cached.
        // All calls reserve their slots in the parent before any child starts;
        // a call the accounting refuses is settled here, as in sequential mode.
        foreach ($runnable as $index => $call) {
            try {
                $this->checkToolRuns($call, $state, $tools);
            } catch (Throwable $e) {
                $this->handleError($e, $call);
                $executedCalls[$index] = $call;
                unset($runnable[$index]);
            }
        }

        if ($runnable !== []) {
            $executedCalls += $recordedBatch ? $this->settleRecordedBatch($runnable) : $this->runConcurrently($runnable, $tools);
        }

        // Results go out in the original call order: rejected calls
        // interleave with executed ones at their natural positions.
        ksort($executedCalls);

        foreach ($executedCalls as $call) {
            yield new ToolResultChunk($call);

            $this->emit(new ToolCalled($call));
        }

        return $executedCalls;
    }

    /**
     * Each call keeps the records ToolNode keeps for it, written here in the
     * parent: its start before any child forks, its result once the children
     * return. A turn recovered here or on the sequential path therefore
     * settles the same calls: a recorded result is restored, a call started
     * without one is reported interrupted, and only calls never started run.
     * A child's failure fails the run once the other children's results are
     * recorded: they finished too.
     *
     * @param array<int, ToolCall> $runnable
     * @return array<int, ToolCall>
     * @throws Throwable
     */
    protected function runConcurrently(array $runnable, ToolRegistry $tools): array
    {
        $starting = [];
        foreach ($runnable as $index => $call) {
            $memoKey = $this->toolMemoKey($call, $index);
            $recorded = $this->recallMemo($memoKey);

            if ($recorded !== null) {
                $call->setResult($recorded);
            } elseif ($this->recallMemo("{$memoKey}.started") === true) {
                $call->setResult($this->memoize($memoKey, fn (): string|ToolOutput => $this->interruptedResult($call)));
            } else {
                $this->memoize("{$memoKey}.started", fn (): bool => true);
                $starting[$index] = $call;
            }
        }

        $failure = null;
        foreach ($this->runInChildren($starting, $tools) as $index => $outcome) {
            $call = $starting[$index];
            try {
                $call->setResult($this->memoize($this->toolMemoKey($call, $index), function () use ($outcome, $call): string|ToolOutput {
                    if ($outcome instanceof ToolException) {
                        $this->handleError($outcome, $call);

                        return $call->getResult();
                    }

                    return $outcome;
                }));
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }

        if ($failure instanceof Throwable) {
            throw $failure;
        }

        return $runnable;
    }

    /**
     * Releases up to 4.1.34 recorded a forked batch whole, under one memo, and
     * a turn that failed under them may recover after the upgrade. Its record
     * settles it: results restored by position, a child failure reported
     * interrupted unless the error handler turns it into a result, and every
     * call interrupted when the batch died before its record.
     *
     * @param array<int, ToolCall> $runnable
     * @return array<int, ToolCall>
     * @throws Throwable
     */
    protected function settleRecordedBatch(array $runnable): array
    {
        $results = $this->recallMemo('parallel.tools');

        foreach (array_values($runnable) as $position => $call) {
            $outcome = $results === null ? $this->interruptedResult($call) : $this->childOutcome($results[$position]);

            if (!$outcome instanceof ToolException) {
                $call->setResult($outcome);
                continue;
            }

            try {
                $this->handleError($outcome, $call);
            } catch (ToolException) {
                $call->setResult($this->interruptedResult($call));
            }
        }

        return $runnable;
    }

    /**
     * Runs each call in a child of its own, its tool resolved in the parent
     * before forking. spatie/fork returns the outcomes in the order the
     * children finished: they come back in call order, so the parent records
     * them in the same order every time.
     *
     * @param array<int, ToolCall> $calls
     * @return array<int, string|ToolOutput|ToolException> Each call's result, or the failure its child reported, in call order.
     * @throws ToolException
     */
    protected function runInChildren(array $calls, ToolRegistry $tools): array
    {
        if ($calls === []) {
            return [];
        }

        $tasks = [];
        foreach ($calls as $call) {
            $tasks[] = $this->childTask($this->resolveTool($call, $tools));
        }

        $indexes = array_keys($calls);
        $outcomes = [];
        foreach ($this->runInChildProcesses($tasks) as $position => $serialized) {
            $outcomes[$indexes[$position]] = $this->childOutcome($serialized);
        }

        ksort($outcomes);

        return $outcomes;
    }

    /**
     * A child returns the serialized result only: the tool object and its
     * dependencies never cross the process boundary.
     *
     * @return Closure(): string
     */
    protected function childTask(ToolInterface $tool): Closure
    {
        $beforeChild = $this->beforeChild;
        $afterChild = $this->afterChild;

        return function () use ($tool, $beforeChild, $afterChild): string {
            try {
                if ($beforeChild instanceof Closure) {
                    $beforeChild();
                }

                try {
                    $tool->execute();
                } finally {
                    if ($afterChild instanceof Closure) {
                        $afterChild();
                    }
                }

                return serialize($tool->getResult());
            } catch (Throwable $exception) {
                return serialize([
                    'error' => true,
                    'exception_class' => $exception::class,
                    'exception_message' => $exception->getMessage(),
                    'exception_code' => $exception->getCode(),
                    'tool_name' => $tool->getName(),
                ]);
            }
        };
    }

    /**
     * What a child returned: the call's result, or the failure it reported.
     * The original exception lives in the child process, so the failure names it.
     */
    protected function childOutcome(string $serialized): string|ToolOutput|ToolException
    {
        $data = unserialize($serialized);

        if (is_array($data) && ($data['error'] ?? false) === true) {
            return new ToolException(
                "Tool {$data['tool_name']} failed with {$data['exception_class']}: {$data['exception_message']}",
                (int) $data['exception_code'],
            );
        }

        return $data;
    }

    /**
     * spatie/fork replaces the SIGTERM, SIGINT and SIGQUIT handlers with its
     * own, which kill the process, and never restores them: a queue worker
     * would lose its graceful shutdown for good after one parallel batch.
     *
     * @param array<int, Closure(): string> $tasks
     * @return array<int, string>
     */
    protected function runInChildProcesses(array $tasks): array
    {
        $handlers = [];
        foreach ([SIGINT, SIGQUIT, SIGTERM] as $signal) {
            $handlers[$signal] = pcntl_signal_get_handler($signal);
        }
        $asyncSignals = pcntl_async_signals();

        try {
            return Fork::new()->run(...$tasks);
        } finally {
            foreach ($handlers as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
            pcntl_async_signals($asyncSignals);
        }
    }
}
