<?php

declare(strict_types=1);

namespace NeuronAI\Tests\Workflow\Executor;

use Amp\Future;
use NeuronAI\Exceptions\PersistenceException;
use NeuronAI\Exceptions\WorkflowException;
use NeuronAI\Tests\Workflow\Persistence\Stub\CountingPersistence;
use NeuronAI\Tests\Workflow\Persistence\Stub\RecordingPersistence;
use NeuronAI\Tests\Workflow\Persistence\Stub\SuspendingPersistence;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Executor\Ignition;
use NeuronAI\Workflow\Executor\StepResult;
use NeuronAI\Workflow\Executor\WorkflowControl;
use NeuronAI\Workflow\Executor\WorkflowRunStore;
use NeuronAI\Workflow\Persistence\InMemoryPersistence;
use NeuronAI\Workflow\Persistence\PhpSerializer;
use NeuronAI\Workflow\WorkflowState;
use NeuronAI\Workflow\WorkflowStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;
use RuntimeException;

use function Amp\async;
use function Amp\delay;
use function time;

class WorkflowRunStoreTest extends TestCase
{
    protected function leasedStore(RecordingPersistence $persistence, int $leaseExpiresAt): WorkflowRunStore
    {
        $store = new WorkflowRunStore($persistence, new PhpSerializer(), 'workflow-1', leaseTimeout: 300);
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running, leaseExpiresAt: $leaseExpiresAt),
            new Ignition('run-1', new StartEvent()),
        );

        return $store;
    }

    public function test_initializes_and_loads_one_run_partition(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();
        $control = new WorkflowControl('run-1', WorkflowStatus::Running);
        $ignition = new Ignition('run-1', new StartEvent());

        $store = new WorkflowRunStore($persistence, $serializer, 'workflow-1');

        $this->assertTrue($store->initialize($control, $ignition));
        $this->assertSame($control, $store->control());

        $reconstructed = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $this->assertEquals($control, $reconstructed->loadControl());
        $this->assertEquals($ignition, $reconstructed->loadIgnition());
    }

    public function test_rejects_a_second_initialization(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();
        $control = new WorkflowControl('run-1', WorkflowStatus::Running);
        $ignition = new Ignition('run-1', new StartEvent());

        $first = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $second = new WorkflowRunStore($persistence, $serializer, 'workflow-1');

        $this->assertTrue($first->initialize($control, $ignition));
        $this->assertFalse($second->initialize($control, $ignition));
        $this->assertFalse($second->hasControl());
    }

    public function test_replaces_control_and_writes_records_atomically(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();
        $store = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );

        $suspended = new WorkflowControl('run-1', WorkflowStatus::Suspended);
        $step = new StepResult('step-1');
        $store->commitStep($step, $suspended);

        $this->assertSame($suspended, $store->control());
        $this->assertEquals($step, $store->loadStep('step-1'));
    }

    public function test_load_step_returns_null_when_record_is_absent(): void
    {
        $store = new WorkflowRunStore(
            new InMemoryPersistence(),
            new PhpSerializer(),
            'workflow-1',
        );

        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );
        $this->assertNull($store->loadStep('missing-step'));
    }

    public function test_a_missing_deferred_step_record_is_refused_by_name(): void
    {
        $store = new WorkflowRunStore(new InMemoryPersistence(), new PhpSerializer(), 'workflow-1');
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );

        $this->expectException(PersistenceException::class);
        $this->expectExceptionMessage("Missing deferred step record 'run-1/missing-step' for workflow ID 'workflow-1'.");

        $store->loadDeferredStep('missing-step');
    }

    public function test_load_step_rejects_a_present_record_with_the_wrong_type(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();
        $store = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );
        $control = $persistence->get('workflow-1', '__control');
        $this->assertNotNull($control);
        $persistence->writeIfUnchanged('workflow-1', '__control', $control, [
            'run-1/step-1' => $serializer->serialize('not-a-step-result'),
        ]);

        $this->expectException(PersistenceException::class);
        $this->expectExceptionMessage(
            "Invalid step record 'run-1/step-1' for workflow ID 'workflow-1'.",
        );

        $reader = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $reader->loadControl();
        $reader->loadStep('step-1');
    }

    public function test_load_step_rejects_an_undecodable_record(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();
        $store = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );
        $control = $persistence->get('workflow-1', '__control');
        $this->assertNotNull($control);
        $this->assertTrue($persistence->writeIfUnchanged(
            'workflow-1',
            '__control',
            $control,
            ['run-1/step-1' => 'not-serialized-data'],
        ));

        $this->expectException(PersistenceException::class);
        $this->expectExceptionMessage(
            "Invalid step record 'run-1/step-1' for workflow ID 'workflow-1'.",
        );

        $reader = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $reader->loadControl();
        $reader->loadStep('step-1');
    }

    public function test_stale_store_cannot_write_after_another_store_changes_control(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();
        $owner = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $stale = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $owner->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );
        $stale->loadControl();
        $owner->replaceControl(new WorkflowControl('run-1', WorkflowStatus::Suspended));

        $this->expectException(WorkflowException::class);
        $this->expectExceptionMessage('Stale execution attempt 1');

        $stale->commitStep(new StepResult('step-1'));
    }

    public function test_memoizer_writes_require_the_current_control_value(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();
        $owner = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $stale = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $owner->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );
        $stale->loadControl();
        $memoizer = $stale->memoizer('step-1');
        $owner->replaceControl(new WorkflowControl('run-1', WorkflowStatus::Suspended));

        $this->expectException(WorkflowException::class);
        $this->expectExceptionMessage('Stale execution attempt 1');

        $memoizer->memo('provider', fn (): string => 'result');
    }

    public function test_concurrent_fibers_sharing_a_store_commit_one_after_another(): void
    {
        $persistence = new SuspendingPersistence();
        $store = new WorkflowRunStore($persistence, new PhpSerializer(), 'workflow-1', leaseTimeout: 300);
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running, leaseExpiresAt: 1000),
            new Ignition('run-1', new StartEvent()),
        );

        // Each Fiber derives its control from the current one and suspends
        // inside the backend's write.
        $commit = fn (int $lease): Future => async(fn () => $store->exclusively(
            fn () => $store->commitStep(new StepResult("step-{$lease}"), $store->control()->heartbeat($lease)),
        ));
        Future\await([$commit(2000), $commit(3000)]);

        $reloaded = new WorkflowRunStore($persistence, new PhpSerializer(), 'workflow-1', leaseTimeout: 300);
        $this->assertSame(3000, $reloaded->loadControl()?->leaseExpiresAt);
        $this->assertNotNull($reloaded->loadStep('step-2000'));
        $this->assertNotNull($reloaded->loadStep('step-3000'));
    }

    public function test_a_failing_operation_releases_the_store_to_a_waiting_fiber(): void
    {
        $persistence = new SuspendingPersistence();
        $store = new WorkflowRunStore($persistence, new PhpSerializer(), 'workflow-1');
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );

        $failing = async(fn (): mixed => $store->exclusively(function () use ($store): never {
            $store->commitStep(new StepResult('step-1'));
            throw new RuntimeException('Failed after the commit.');
        }));
        $waiting = async(fn () => $store->exclusively(fn () => $store->commitStep(new StepResult('step-2'))));

        $waiting->await();
        $this->assertNotNull($store->loadStep('step-2'));
        $this->expectExceptionMessage('Failed after the commit.');
        $failing->await();
    }

    public function test_a_cancelled_waiter_hands_the_store_to_the_next_one(): void
    {
        $store = new WorkflowRunStore(new InMemoryPersistence(), new PhpSerializer(), 'workflow-1');
        $entered = [];

        /** @var Suspension<null>|null $holding */
        $holding = null;
        $holder = async(function () use ($store, &$holding): void {
            $store->exclusively(function () use (&$holding): void {
                $holding = EventLoop::getSuspension();
                $holding->suspend();
            });
        });

        // A Fiber has one suspension, so this is the one the waiter queues.
        /** @var Suspension<null>|null $waiting */
        $waiting = null;
        $cancelled = async(function () use ($store, &$waiting, &$entered): void {
            $waiting = EventLoop::getSuspension();
            $store->exclusively(function () use (&$entered): void {
                $entered[] = 'cancelled';
            });
        });
        $next = async(function () use ($store, &$entered): void {
            $store->exclusively(function () use (&$entered): void {
                $entered[] = 'next';
            });
        });

        delay(0);
        $waiting->throw(new RuntimeException('Cancelled while waiting.'));
        $holding->resume();

        $holder->await();
        $next->await();
        $this->assertSame(['next'], $entered);
        $this->expectExceptionMessage('Cancelled while waiting.');
        $cancelled->await();
    }

    public function test_existing_memoizer_uses_the_stores_latest_control_snapshot(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();
        $store = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );
        $memoizer = $store->memoizer('step-1');

        $store->replaceControl(new WorkflowControl('run-1', WorkflowStatus::Suspended));

        $this->assertSame('result', $memoizer->memo('provider', fn (): string => 'result'));
        $this->assertSame('result', $memoizer->memo('provider', fn (): string => 'must-not-run'));
    }

    public function test_memoized_null_is_replayed_without_repeating_the_operation(): void
    {
        $persistence = new InMemoryPersistence();
        $memoizer = \NeuronAI\Tests\Support\WorkflowTestStore::memoizer($persistence, 'workflow-1', 'step-1');
        $calls = 0;
        $operation = function () use (&$calls): mixed {
            $calls++;
            return null;
        };

        $this->assertNull($memoizer->memo('nullable', $operation));
        $replayed = \NeuronAI\Tests\Support\WorkflowTestStore::memoizer($persistence, 'workflow-1', 'step-1');
        $this->assertNull($replayed->memo('nullable', $operation));
        $this->assertSame(1, $calls);
    }

    public function test_deletes_only_the_owned_partition(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();
        $owner = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $stale = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $owner->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );
        $stale->loadControl();
        $owner->replaceControl(new WorkflowControl('run-1', WorkflowStatus::Suspended));

        $this->assertFalse($stale->deleteIfOwned());
        $this->assertTrue($owner->deleteIfOwned());
        $this->assertNull($persistence->get('workflow-1', '__control'));
    }

    public function test_checkpoint_and_outcome_are_run_scoped_records_beside_control(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();
        $store = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );
        $this->assertNull($store->loadCheckpoint());
        $this->assertNull($store->loadOutcome());

        $checkpoint = new WorkflowState(['phase' => 'paused']);
        $suspended = new WorkflowControl('run-1', WorkflowStatus::Suspended);
        $store->commitCheckpoint($checkpoint, $suspended);

        $this->assertSame($suspended, $store->control());
        $this->assertEquals($checkpoint, $store->loadCheckpoint());
        $this->assertNotNull($persistence->get('workflow-1', 'run-1/__checkpoint'));
        // The fence stays small: workflow state never rides inside __control.
        $this->assertStringNotContainsString('paused', (string) $persistence->get('workflow-1', '__control'));

        $outcome = new WorkflowState(['phase' => 'done']);
        $completed = new WorkflowControl('run-1', WorkflowStatus::Completed);
        $store->commitOutcome($outcome, $completed);

        $this->assertSame($completed, $store->control());
        $this->assertEquals($outcome, $store->loadOutcome());
        $this->assertNotNull($persistence->get('workflow-1', 'run-1/__outcome'));
        $this->assertStringNotContainsString('done', (string) $persistence->get('workflow-1', '__control'));
    }

    public function test_load_checkpoint_rejects_a_present_record_with_the_wrong_type(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();
        $store = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );
        $control = $persistence->get('workflow-1', '__control');
        $this->assertNotNull($control);
        $persistence->writeIfUnchanged('workflow-1', '__control', $control, [
            'run-1/__checkpoint' => $serializer->serialize('not-a-state'),
        ]);

        $this->expectException(PersistenceException::class);
        $this->expectExceptionMessage(
            "Invalid checkpoint record 'run-1/__checkpoint' for workflow ID 'workflow-1'.",
        );

        $reader = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $reader->loadControl();
        $reader->loadCheckpoint();
    }

    public function test_a_fresh_run_resolves_unwritten_records_without_reading_the_backend(): void
    {
        $persistence = new CountingPersistence();
        $store = new WorkflowRunStore($persistence, new PhpSerializer(), 'workflow-1');
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );
        $persistence->reads = 0;
        $calls = 0;
        $nullable = function () use (&$calls): mixed {
            $calls++;
            return null;
        };

        $this->assertNull($store->loadStep('step-1'));
        $this->assertNull($store->recallMemo('step-1', 'provider'));
        $this->assertSame('result', $store->memo('step-1', 'provider', fn (): string => 'result'));
        $this->assertSame('result', $store->memo('step-1', 'provider', fn (): string => 'must-not-run'));
        $this->assertNull($store->memo('step-1', 'nullable', $nullable));
        $this->assertNull($store->memo('step-1', 'nullable', $nullable));
        $store->commitStep(new StepResult('step-1'));
        $this->assertEquals(new StepResult('step-1'), $store->loadStep('step-1'));

        $this->assertSame(1, $calls);
        $this->assertSame(0, $persistence->reads);
    }

    public function test_a_continuation_reads_each_record_once_and_serves_its_own_writes(): void
    {
        $persistence = new CountingPersistence();
        $serializer = new PhpSerializer();
        $owner = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $owner->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );
        $owner->commitStep(new StepResult('step-1'));

        $continuation = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $continuation->loadControl();
        $persistence->reads = 0;

        $this->assertEquals(new StepResult('step-1'), $continuation->loadStep('step-1'));
        $this->assertEquals(new StepResult('step-1'), $continuation->loadStep('step-1'));
        $this->assertSame(1, $persistence->reads);

        $this->assertNull($continuation->recallMemo('step-2', 'provider'));
        $this->assertNull($continuation->recallMemo('step-2', 'provider'));
        $this->assertSame(2, $persistence->reads);

        $this->assertSame('result', $continuation->memo('step-2', 'provider', fn (): string => 'result'));
        $this->assertSame('result', $continuation->recallMemo('step-2', 'provider'));
        $this->assertSame(2, $persistence->reads);
    }

    public function test_reloading_control_discards_the_segment_cache(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();
        $igniter = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $igniter->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );
        $this->assertNull($igniter->loadStep('step-1'));

        // A write behind the igniter's back, which the engine never does
        // while the fence holds; reloading control re-anchors the view.
        $writer = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $writer->loadControl();
        $writer->commitStep(new StepResult('step-1'));

        $this->assertNull($igniter->loadStep('step-1'));
        $igniter->loadControl();
        $this->assertEquals(new StepResult('step-1'), $igniter->loadStep('step-1'));
    }

    public function test_cached_records_are_deserialized_on_access_as_detached_snapshots(): void
    {
        $store = new WorkflowRunStore(new InMemoryPersistence(), new PhpSerializer(), 'workflow-1');
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );

        $first = $store->memo('step-1', 'state', fn (): WorkflowState => new WorkflowState(['n' => 1]));
        $first->set('n', 2);

        $this->assertSame(1, $store->recallMemo('step-1', 'state')->get('n'));
    }

    public function test_a_refused_write_leaves_no_cached_record(): void
    {
        $persistence = new CountingPersistence();
        $serializer = new PhpSerializer();
        $owner = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $stale = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $owner->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );
        $stale->loadControl();
        $owner->replaceControl(new WorkflowControl('run-1', WorkflowStatus::Suspended));

        try {
            $stale->commitStep(new StepResult('step-1'));
            $this->fail('The stale write should be refused.');
        } catch (WorkflowException) {
        }

        $persistence->reads = 0;
        $this->assertNull($stale->loadStep('step-1'));
        $this->assertSame(1, $persistence->reads);
    }

    public function test_a_control_record_of_another_type_is_refused(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();
        $persistence->initializeIfAbsent('workflow-1', '__control', $serializer->serialize(new WorkflowState()));
        $store = new WorkflowRunStore($persistence, $serializer, 'workflow-1');

        $this->expectException(WorkflowException::class);
        $this->expectExceptionMessage("Invalid __control record for workflow ID 'workflow-1'.");

        $store->loadControl();
    }

    public function test_an_unloaded_store_refuses_to_address_records(): void
    {
        $store = new WorkflowRunStore(new InMemoryPersistence(), new PhpSerializer(), 'workflow-1');

        $this->expectException(WorkflowException::class);
        $this->expectExceptionMessage("Workflow ID 'workflow-1' has no loaded control record.");

        $store->commitStep(new StepResult('step-1'));
    }

    public function test_an_unloaded_store_cannot_delete_the_partition(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();
        (new WorkflowRunStore($persistence, $serializer, 'workflow-1'))->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );

        try {
            (new WorkflowRunStore($persistence, $serializer, 'workflow-1'))->deleteIfOwned();
            $this->fail('A store that never read control must not delete the partition.');
        } catch (WorkflowException $e) {
            $this->assertSame("Workflow ID 'workflow-1' has no loaded control snapshot.", $e->getMessage());
        }

        $this->assertNotNull($persistence->get('workflow-1', '__control'));
    }

    public function test_a_deleted_partition_leaves_the_store_without_control(): void
    {
        $persistence = new InMemoryPersistence();
        $store = new WorkflowRunStore($persistence, new PhpSerializer(), 'workflow-1');
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );
        $store->commitStep(new StepResult('step-1'));

        $this->assertTrue($store->deleteIfOwned());

        $this->assertFalse($store->hasControl());
        $this->assertNull($persistence->get('workflow-1', '__ignition'));
        $this->assertNull($persistence->get('workflow-1', 'run-1/step-1'));
    }

    public function test_an_ignition_record_of_another_type_is_treated_as_missing(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();
        $persistence->initializeIfAbsent('workflow-1', '__control', $serializer->serialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
        ), ['__ignition' => $serializer->serialize(new StartEvent())]);

        $this->assertNull((new WorkflowRunStore($persistence, $serializer, 'workflow-1'))->loadIgnition());
    }

    public function test_records_of_another_generation_are_unreachable(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();
        $persistence->initializeIfAbsent('workflow-1', '__control', $serializer->serialize(
            new WorkflowControl('run-2', WorkflowStatus::Running),
        ), [
            'run-1/step-1' => $serializer->serialize(new StepResult('step-1')),
            'run-1/step-1::provider' => $serializer->serialize('stale memo'),
            'run-1/__checkpoint' => $serializer->serialize(new WorkflowState(['stale' => true])),
        ]);
        $store = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $store->loadControl();

        $this->assertNull($store->loadStep('step-1'));
        $this->assertNull($store->memoizer('step-1')->get('provider'));
        $this->assertNull($store->loadCheckpoint());
        $this->assertSame('fresh memo', $store->memo('step-1', 'provider', fn (): string => 'fresh memo'));
        $this->assertSame($serializer->serialize('fresh memo'), $persistence->get('workflow-1', 'run-2/step-1::provider'));
        $this->assertSame($serializer->serialize('stale memo'), $persistence->get('workflow-1', 'run-1/step-1::provider'));
    }

    public function test_memos_are_scoped_to_their_step_and_name(): void
    {
        $store = new WorkflowRunStore(new InMemoryPersistence(), new PhpSerializer(), 'workflow-1');
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );
        $first = $store->memoizer('step-1');
        $second = $store->memoizer('step-2');

        $first->memo('provider', fn (): string => 'step-1 provider');
        $second->memo('provider', fn (): string => 'step-2 provider');

        $this->assertSame('step-1 provider', $first->get('provider'));
        $this->assertSame('step-2 provider', $second->get('provider'));
        $this->assertNull($first->get('other'));
    }

    public function test_a_failing_memoized_operation_records_nothing(): void
    {
        $store = new WorkflowRunStore(new InMemoryPersistence(), new PhpSerializer(), 'workflow-1');
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );

        try {
            $store->memo('step-1', 'provider', fn (): string => throw new RuntimeException('provider down'));
            $this->fail('The operation failure must propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('provider down', $e->getMessage());
        }

        $this->assertSame('retried', $store->memo('step-1', 'provider', fn (): string => 'retried'));
    }

    /** @return iterable<string, array{int, list<list<string>>}> */
    public static function leaseAhead(): iterable
    {
        yield 'more than half of the lease ahead' => [200, [['run-1/step-1::provider']]];
        yield 'half of the lease passed' => [150, [['run-1/step-1::provider', '__control']]];
    }

    /** @param list<list<string>> $writes */
    #[DataProvider('leaseAhead')]
    public function test_a_memo_carries_the_lease_renewal_once_half_of_the_lease_has_passed(int $secondsAhead, array $writes): void
    {
        $persistence = new RecordingPersistence();
        $store = $this->leasedStore($persistence, time() + $secondsAhead);
        $persistence->writes = [];

        $store->memo('step-1', 'provider', fn (): string => 'result');

        $this->assertSame($writes, $persistence->writes);
    }

    public function test_a_heartbeat_renews_the_lease_once_half_of_it_has_passed_and_writes_nothing_before(): void
    {
        $persistence = new RecordingPersistence();
        $store = $this->leasedStore($persistence, time() + 150);
        $persistence->writes = [];
        $renewedUntil = time() + 300;

        $store->heartbeat();
        $store->heartbeat();

        // The first call renewed the lease, so the second had more than half of it ahead.
        $this->assertSame([['__control']], $persistence->writes);
        $reader = new WorkflowRunStore($persistence, new PhpSerializer(), 'workflow-1');
        $this->assertGreaterThanOrEqual($renewedUntil, $reader->loadControl()->leaseExpiresAt);
    }

    public function test_a_run_without_a_lease_gets_no_renewal(): void
    {
        $persistence = new RecordingPersistence();
        $store = new WorkflowRunStore($persistence, new PhpSerializer(), 'workflow-1');
        $store->initialize(new WorkflowControl('run-1', WorkflowStatus::Running), new Ignition('run-1', new StartEvent()));
        $persistence->writes = [];

        $store->heartbeat();
        $store->memo('step-1', 'provider', fn (): string => 'result');

        $this->assertSame([['run-1/step-1::provider']], $persistence->writes);
    }

    public function test_load_outcome_rejects_a_present_record_with_the_wrong_type(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();
        $persistence->initializeIfAbsent('workflow-1', '__control', $serializer->serialize(
            new WorkflowControl('run-1', WorkflowStatus::Completed),
        ), ['run-1/__outcome' => $serializer->serialize(new StepResult('step-1'))]);
        $store = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $store->loadControl();

        $this->expectException(PersistenceException::class);
        $this->expectExceptionMessage("Invalid outcome record 'run-1/__outcome' for workflow ID 'workflow-1'.");

        $store->loadOutcome();
    }
}
