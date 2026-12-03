<?php

declare(strict_types=1);

namespace NeuronAI\Workflow\Executor;

use Closure;
use Fiber;
use NeuronAI\Exceptions\PersistenceException;
use NeuronAI\Exceptions\WorkflowException;
use NeuronAI\Exceptions\WorkflowRefusedException;
use NeuronAI\Workflow\Persistence\PersistenceInterface;
use NeuronAI\Workflow\Persistence\Serializer;
use NeuronAI\Workflow\RefusalReason;
use NeuronAI\Workflow\WorkflowState;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;
use Throwable;

use function array_key_exists;
use function array_search;
use function array_shift;
use function array_splice;
use function time;

/**
 * Persistence protocol for one Workflow run partition.
 *
 * The engine and the segment own lifecycle decisions; this store owns reserved
 * records, serialization, and the raw control snapshot used to fence every mutation.
 */
final class WorkflowRunStore
{
    protected const IGNITION_KEY = '__ignition';
    protected const CONTROL_KEY = '__control';

    /**
     * Workflow state records live beside control, never inside it, so the
     * fence stays small. They are keyed under the run ID like steps: a
     * process holding an older control cannot read a successor generation's
     * state, only its own or nothing.
     */
    protected const CHECKPOINT_KEY = '__checkpoint';
    protected const OUTCOME_KEY = '__outcome';

    protected ?WorkflowControl $control = null;

    protected ?string $controlSnapshot = null;

    /**
     * Segment-local view of the run's records: serialized bytes per key, or
     * null for a record known to be absent. It can never go stale while the
     * control fence holds, because every other execution path changes
     * control before it can add a record. Reading each key at most once
     * removes the duplicate lookups of a continuation; entries are replaced
     * by the exact bytes a confirmed write committed.
     *
     * @var array<string, string|null>
     */
    protected array $records = [];

    /**
     * True after this store ignited the partition: no record can exist that
     * it did not write, so unknown keys are absent without a backend read.
     */
    protected bool $freshRun = false;

    /**
     * Holder of the store's write lock: concurrent branches share the store,
     * and a write that suspends inside the backend must not see the control
     * it derives from or the snapshot it expects change underneath it.
     */
    protected ?Fiber $holder = null;

    protected int $holds = 0;

    /** @var list<Suspension<null>> */
    protected array $waiting = [];

    public function __construct(
        protected PersistenceInterface $persistence,
        protected Serializer $serializer,
        public readonly string $workflowId,
        public readonly ?int $leaseTimeout = null,
    ) {
    }

    public function initialize(WorkflowControl $control, Ignition $ignition): bool
    {
        $records = [self::IGNITION_KEY => $this->serializer->serialize($ignition)];
        $controlSnapshot = $this->serializer->serialize($control);

        if (!$this->persistence->initializeIfAbsent(
            $this->workflowId,
            self::CONTROL_KEY,
            $controlSnapshot,
            $records,
        )) {
            return false;
        }

        $this->control = $control;
        $this->controlSnapshot = $controlSnapshot;
        $this->resetRecords(freshRun: true);

        return true;
    }

    /**
     * @throws WorkflowException
     */
    public function loadControl(): ?WorkflowControl
    {
        $this->resetRecords();

        $raw = $this->persistence->get($this->workflowId, self::CONTROL_KEY);
        if ($raw === null) {
            $this->control = null;
            $this->controlSnapshot = null;
            return null;
        }

        $control = $this->serializer->unserialize($raw);
        if (!$control instanceof WorkflowControl) {
            throw new WorkflowException("Invalid __control record for workflow ID '{$this->workflowId}'.");
        }

        $this->control = $control;
        $this->controlSnapshot = $raw;

        return $control;
    }

    public function loadIgnition(): ?Ignition
    {
        $raw = $this->persistence->get($this->workflowId, self::IGNITION_KEY);
        $ignition = $raw === null ? null : $this->serializer->unserialize($raw);

        return $ignition instanceof Ignition ? $ignition : null;
    }

    /**
     * @throws WorkflowException
     */
    public function control(): WorkflowControl
    {
        if (!$this->hasControl()) {
            throw new WorkflowException("Workflow ID '{$this->workflowId}' has no loaded control record.");
        }

        return $this->control;
    }

    public function hasControl(): bool
    {
        return $this->control instanceof WorkflowControl;
    }

    /**
     * Runs the operation as the store's only writer. Read control, derive
     * the next one and commit it inside one call, so a concurrent branch
     * cannot commit in between. Reentrant for the holding Fiber.
     *
     * Contention needs concurrent Fibers, so only then does a waiter suspend
     * on the Revolt event loop the Fibers run on.
     *
     * @template T
     * @param Closure(): T $operation
     * @return T
     * @internal
     */
    public function exclusively(Closure $operation): mixed
    {
        $fiber = Fiber::getCurrent();
        if ($this->holds === 0 || $this->holder !== $fiber) {
            while ($this->holds > 0) {
                $this->awaitRelease();
            }
            $this->holder = $fiber;
        }

        $this->holds++;
        try {
            return $operation();
        } finally {
            if (--$this->holds === 0) {
                $this->holder = null;
                $this->wakeNextWaiter();
            }
        }
    }

    public function replaceControl(WorkflowControl $control): void
    {
        $this->commit([], $control);
    }

    /**
     * @throws WorkflowRefusedException
     */
    public function commitStep(StepResult $step, ?WorkflowControl $control = null): void
    {
        $this->commit([$this->recordKey($step->getStepId()) => $step], $control);
    }

    /** The suspended run's state, committed together with its suspension.
     * @throws WorkflowRefusedException
     */
    public function commitCheckpoint(WorkflowState $checkpoint, WorkflowControl $control): void
    {
        $this->commit([$this->recordKey(self::CHECKPOINT_KEY) => $checkpoint], $control);
    }

    /**
     * The retained terminal state, committed together with its completion.
     *
     * @throws WorkflowRefusedException
     */
    public function commitOutcome(WorkflowState $outcome, WorkflowControl $control): void
    {
        $this->commit([$this->recordKey(self::OUTCOME_KEY) => $outcome], $control);
    }

    /**
     * @throws WorkflowException
     */
    public function deleteIfOwned(): bool
    {
        return $this->exclusively(function (): bool {
            $deleted = $this->persistence->deleteIfUnchanged(
                $this->workflowId,
                self::CONTROL_KEY,
                $this->expectedControlValue(),
            );

            if ($deleted) {
                $this->control = null;
                $this->controlSnapshot = null;
                $this->resetRecords();
            }

            return $deleted;
        });
    }

    /**
     * @throws PersistenceException
     */
    public function loadStep(string $stepId): ?StepResult
    {
        return $this->loadRecord($stepId, StepResult::class, 'step');
    }

    /**
     * The step of an interruption control still queues: its record must
     * exist, so a missing one is lost data, not a step yet to run.
     *
     * @throws PersistenceException
     */
    public function loadDeferredStep(string $stepId): StepResult
    {
        return $this->loadStep($stepId) ?? throw new PersistenceException(
            "Missing deferred step record '{$this->recordKey($stepId)}' for workflow ID '{$this->workflowId}'."
        );
    }

    /**
     * @throws PersistenceException
     */
    public function loadCheckpoint(): ?WorkflowState
    {
        return $this->loadRecord(self::CHECKPOINT_KEY, WorkflowState::class, 'checkpoint');
    }

    /**
     * @throws PersistenceException
     */
    public function loadOutcome(): ?WorkflowState
    {
        return $this->loadRecord(self::OUTCOME_KEY, WorkflowState::class, 'outcome');
    }

    public function memoizer(string $stepId): StepMemoizer
    {
        return new StepMemoizer($this, $stepId);
    }

    /**
     * @throws WorkflowRefusedException
     */
    public function memo(string $stepId, string $name, Closure $operation): mixed
    {
        $key = $this->memoKey($stepId, $name);
        $recorded = $this->readRecord($key);
        if ($recorded !== null) {
            return $this->serializer->unserialize($recorded);
        }

        $value = $operation();
        $this->exclusively(fn () => $this->commit([$key => $value], $this->renewedLease()));

        return $value;
    }

    /**
     * Renews the lease once half of it has passed and writes nothing before,
     * so a long node can call it on every iteration of a loop.
     */
    public function heartbeat(): void
    {
        $this->exclusively(function (): void {
            $control = $this->renewedLease();
            if ($control !== $this->control) {
                $this->replaceControl($control);
            }
        });
    }

    public function recallMemo(string $stepId, string $name): mixed
    {
        $recorded = $this->readRecord($this->memoKey($stepId, $name));

        return $recorded === null ? null : $this->serializer->unserialize($recorded);
    }

    /**
     * A run-scoped record of the expected class, or null when absent. A
     * present record that cannot be decoded or has another type fails loudly:
     * treating it as absent would silently re-execute committed work.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T|null
     * @throws PersistenceException
     */
    protected function loadRecord(string $name, string $class, string $kind): ?object
    {
        $key = $this->recordKey($name);
        $raw = $this->readRecord($key);
        if ($raw === null) {
            return null;
        }

        try {
            $record = $this->serializer->unserialize($raw);
        } catch (Throwable $e) {
            throw new PersistenceException(
                "Invalid {$kind} record '{$key}' for workflow ID '{$this->workflowId}'.",
                $e->getCode(),
                previous: $e,
            );
        }

        if (!$record instanceof $class) {
            throw new PersistenceException(
                "Invalid {$kind} record '{$key}' for workflow ID '{$this->workflowId}'."
            );
        }

        return $record;
    }

    /**
     * The serialized bytes of a run record, or null when absent. Every
     * access deserializes afresh, so callers always get a detached snapshot.
     */
    protected function readRecord(string $key): ?string
    {
        if (!array_key_exists($key, $this->records)) {
            $this->records[$key] = $this->freshRun ? null : $this->persistence->get($this->workflowId, $key);
        }

        return $this->records[$key];
    }

    /**
     * @param array<string, mixed> $records
     * @throws WorkflowException
     */
    protected function commit(array $records, ?WorkflowControl $control = null): void
    {
        $this->exclusively(function () use ($records, $control): void {
            $committed = $this->serializeRecords($records);
            $writes = $committed;
            $controlSnapshot = $this->expectedControlValue();
            if ($control instanceof WorkflowControl && $control !== $this->control) {
                $controlSnapshot = $this->serializer->serialize($control);
                $writes[self::CONTROL_KEY] = $controlSnapshot;
            }

            if (!$this->persistence->writeIfUnchanged(
                $this->workflowId,
                self::CONTROL_KEY,
                $this->expectedControlValue(),
                $writes,
            )) {
                $current = $this->control();
                throw new WorkflowRefusedException(
                    "Stale execution attempt {$current->executionAttempt} cannot write workflow ID '{$this->workflowId}'.",
                    RefusalReason::StaleAttempt,
                );
            }

            $this->control = $control ?? $this->control;
            $this->controlSnapshot = $controlSnapshot;
            foreach ($committed as $key => $value) {
                $this->records[$key] = $value;
            }
        });
    }

    /**
     * Suspends until a release wakes this Fiber. A waiter that unwinds
     * instead, because its Fiber is destroyed, leaves the queue, so no later
     * release resumes a Fiber that no longer waits for the lock.
     */
    protected function awaitRelease(): void
    {
        /** @var Suspension<null> $suspension */
        $suspension = EventLoop::getSuspension();
        $this->waiting[] = $suspension;
        try {
            $suspension->suspend();
        } finally {
            $position = array_search($suspension, $this->waiting, true);
            if ($position !== false) {
                array_splice($this->waiting, $position, 1);
            }
        }
    }

    protected function wakeNextWaiter(): void
    {
        array_shift($this->waiting)?->resume();
    }

    /**
     * Control with a fresh lease once half of the current one has passed, or
     * unchanged. No other process can take the run while its lease holds, so
     * a renewal skipped before then never hides a takeover.
     *
     * @throws WorkflowException
     */
    protected function renewedLease(): WorkflowControl
    {
        $control = $this->control();
        $expiresAt = $control->leaseExpiresAt;
        $now = time();
        if ($this->leaseTimeout === null || $expiresAt === null || $expiresAt - $now > $this->leaseTimeout / 2) {
            return $control;
        }

        return $control->heartbeat($now + $this->leaseTimeout);
    }

    protected function resetRecords(bool $freshRun = false): void
    {
        $this->records = [];
        $this->freshRun = $freshRun;
    }

    /**
     * @throws WorkflowException
     */
    protected function recordKey(string $name): string
    {
        return $this->control()->runId . '/' . $name;
    }

    /**
     * @throws WorkflowException
     */
    protected function memoKey(string $stepId, string $name): string
    {
        return $this->recordKey($stepId) . '::' . $name;
    }

    /**
     * @throws WorkflowException
     */
    protected function expectedControlValue(): string
    {
        if ($this->controlSnapshot === null) {
            throw new WorkflowException("Workflow ID '{$this->workflowId}' has no loaded control snapshot.");
        }

        return $this->controlSnapshot;
    }

    /**
     * @param array<string, mixed> $records
     * @return array<string, string>
     */
    protected function serializeRecords(array $records): array
    {
        $serialized = [];
        foreach ($records as $key => $value) {
            $serialized[$key] = $this->serializer->serialize($value);
        }

        return $serialized;
    }
}
