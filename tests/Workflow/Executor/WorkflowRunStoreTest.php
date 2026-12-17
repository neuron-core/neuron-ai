<?php

declare(strict_types=1);

namespace NeuronAI\Tests\Workflow\Executor;

use Amp\Future;
use NeuronAI\Exceptions\PersistenceException;
use NeuronAI\Exceptions\WorkflowException;
use NeuronAI\Exceptions\WorkflowRefusedException;
use NeuronAI\Tests\Workflow\Persistence\Stub\CountingPersistence;
use NeuronAI\Tests\Workflow\Persistence\Stub\RecordingPersistence;
use NeuronAI\Tests\Workflow\Persistence\Stub\SuspendingPersistence;
use NeuronAI\Workflow\Events\InterruptEvent;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Executor\ActiveInterrupt;
use NeuronAI\Workflow\Executor\Ignition;
use NeuronAI\Workflow\Executor\StepResult;
use NeuronAI\Workflow\Executor\WorkflowControl;
use NeuronAI\Workflow\Executor\WorkflowRunStore;
use NeuronAI\Workflow\Interrupt\WaitForEventRequest;
use NeuronAI\Workflow\Persistence\InMemoryPersistence;
use NeuronAI\Workflow\Persistence\PhpSerializer;
use NeuronAI\Workflow\RefusalReason;
use NeuronAI\Workflow\WorkflowState;
use NeuronAI\Workflow\WorkflowStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;
use RuntimeException;

use function Amp\async;
use function time;

class WorkflowRunStoreTest extends TestCase
{
    protected function leasedStore(InMemoryPersistence $persistence, int $leaseExpiresAt): WorkflowRunStore
    {
        $store = new WorkflowRunStore($persistence, new PhpSerializer(), 'workflow-1', leaseTimeout: 300);
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running, leaseExpiresAt: $leaseExpiresAt),
            new Ignition('run-1', new StartEvent()),
        );

        return $store;
    }

    protected function runningStore(InMemoryPersistence $persistence): WorkflowRunStore
    {
        $store = new WorkflowRunStore($persistence, new PhpSerializer(), 'workflow-1');
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running),
            new Ignition('run-1', new StartEvent()),
        );

        return $store;
    }

    protected function reloadedControl(InMemoryPersistence $persistence): ?WorkflowControl
    {
        return (new WorkflowRunStore($persistence, new PhpSerializer(), 'workflow-1'))->loadControl();
    }

    protected function waitFor(string $eventName): InterruptEvent
    {
        return new InterruptEvent(new WaitForEventRequest($eventName));
    }

    /**
     * Lets every Fiber started so far run up to its first suspension, before
     * any timer fires.
     */
    protected function letStartedFibersRun(): void
    {
        $main = EventLoop::getSuspension();
        EventLoop::queue($main->resume(...));
        $main->suspend();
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

    public function test_an_interrupting_step_is_numbered_and_queued_in_the_write_of_its_record(): void
    {
        $persistence = new RecordingPersistence();
        $store = new WorkflowRunStore($persistence, new PhpSerializer(), 'workflow-1');
        $store->initialize(
            new WorkflowControl('run-1', WorkflowStatus::Running, nextInterruptId: 4),
            new Ignition('run-1', new StartEvent()),
        );
        $persistence->writes = [];

        $step = $store->commitStep('step-1', $this->waitFor('order.paid'), new WorkflowState());

        $this->assertSame([['run-1/step-1', '__control']], $persistence->writes);
        $this->assertSame(4, $step->getInterruptId());
        $this->assertSame('step-1', $store->control()->interrupt?->stepId);
        $this->assertSame(5, $store->control()->nextInterruptId);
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
            new WorkflowControl(
                'run-1',
                WorkflowStatus::Running,
                nextInterruptId: 3,
                interrupt: new ActiveInterrupt((new WaitForEventRequest('order.paid'))->withId(1), 'step-1'),
                pendingSteps: ['missing-step'],
            ),
            new Ignition('run-1', new StartEvent()),
        );

        $this->expectException(PersistenceException::class);
        $this->expectExceptionMessage("Missing deferred step record 'run-1/missing-step' for workflow ID 'workflow-1'.");

        $store->commitStep('step-1', new StopEvent(), new WorkflowState(), settlesInterrupt: true);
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

        $stale->commitStep('step-1', new StopEvent(), new WorkflowState());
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
        $step = $store->commitStep('step-1', new StopEvent(), new WorkflowState());
        $this->assertEquals($step, $store->loadStep('step-1'));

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
        $step = $owner->commitStep('step-1', new StopEvent(), new WorkflowState());

        $continuation = new WorkflowRunStore($persistence, $serializer, 'workflow-1');
        $continuation->loadControl();
        $persistence->reads = 0;

        $this->assertEquals($step, $continuation->loadStep('step-1'));
        $this->assertEquals($step, $continuation->loadStep('step-1'));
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
        $step = $writer->commitStep('step-1', new StopEvent(), new WorkflowState());

        $this->assertNull($igniter->loadStep('step-1'));
        $igniter->loadControl();
        $this->assertEquals($step, $igniter->loadStep('step-1'));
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
            $stale->commitStep('step-1', new StopEvent(), new WorkflowState());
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

        $store->commitStep('step-1', new StopEvent(), new WorkflowState());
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
        $store->commitStep('step-1', new StopEvent(), new WorkflowState());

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

    /**
     * Each write suspends inside the backend, so the second Fiber reaches its
     * commit while the first one's write is still in flight.
     */
    public function test_concurrent_interruptions_are_numbered_from_the_control_each_write_finds(): void
    {
        $persistence = new SuspendingPersistence();
        $store = $this->runningStore($persistence);

        Future\await([
            async(fn (): StepResult => $store->commitStep('step-a', $this->waitFor('a'), new WorkflowState())),
            async(fn (): StepResult => $store->commitStep('step-b', $this->waitFor('b'), new WorkflowState())),
        ]);

        $control = $this->reloadedControl($persistence);
        $this->assertSame('step-a', $control?->interrupt?->stepId);
        $this->assertSame(1, $control->interrupt->request->getId());
        $this->assertSame(['step-b'], $control->pendingSteps);
        $this->assertSame(3, $control->nextInterruptId);
    }

    public function test_a_memo_written_beside_a_siblings_commit_keeps_its_interruption(): void
    {
        $persistence = new SuspendingPersistence();
        $store = $this->runningStore($persistence);

        Future\await([
            async(fn (): StepResult => $store->commitStep('step-a', $this->waitFor('a'), new WorkflowState())),
            async(fn (): mixed => $store->memo('step-b', 'provider', fn (): string => 'result')),
        ]);

        $this->assertSame('step-a', $this->reloadedControl($persistence)?->interrupt?->stepId);
        $this->assertSame('result', $store->recallMemo('step-b', 'provider'));
    }

    public function test_a_heartbeat_due_beside_a_siblings_commit_renews_the_lease_after_it(): void
    {
        $persistence = new SuspendingPersistence();
        $store = $this->leasedStore($persistence, time() + 150);
        $renewedUntil = time() + 300;

        Future\await([
            async(fn (): StepResult => $store->commitStep('step-a', $this->waitFor('a'), new WorkflowState())),
            async(function () use ($store): void {
                $store->heartbeat();
            }),
        ]);

        $control = $this->reloadedControl($persistence);
        $this->assertSame('step-a', $control?->interrupt?->stepId);
        $this->assertGreaterThanOrEqual($renewedUntil, $control->leaseExpiresAt);
    }

    public function test_marking_the_run_failed_beside_a_siblings_commit_keeps_its_interruption(): void
    {
        $persistence = new SuspendingPersistence();
        $store = $this->runningStore($persistence);

        Future\await([
            async(fn (): StepResult => $store->commitStep('step-a', $this->waitFor('a'), new WorkflowState())),
            async(function () use ($store): void {
                $store->markFailed();
            }),
        ]);

        $control = $this->reloadedControl($persistence);
        $this->assertSame(WorkflowStatus::Failed, $control?->status);
        $this->assertSame('step-a', $control->interrupt?->stepId);
    }

    public function test_a_refused_write_hands_the_turn_to_the_next_writer(): void
    {
        $persistence = new SuspendingPersistence();
        $owner = $this->runningStore($persistence);
        $stale = new WorkflowRunStore($persistence, new PhpSerializer(), 'workflow-1');
        $stale->loadControl();
        $owner->replaceControl(new WorkflowControl('run-1', WorkflowStatus::Suspended));

        $first = async(fn (): StepResult => $stale->commitStep('step-a', new StopEvent(), new WorkflowState()));
        $second = async(fn (): StepResult => $stale->commitStep('step-b', new StopEvent(), new WorkflowState()));

        // The second write reaches the backend, and its own refusal, only once the first lets go.
        foreach ([$first, $second] as $write) {
            try {
                $write->await();
                $this->fail('A stale write must be refused.');
            } catch (WorkflowRefusedException $e) {
                $this->assertSame(RefusalReason::StaleAttempt, $e->reason);
            }
        }
    }

    public function test_a_waiter_that_unwinds_leaves_the_line(): void
    {
        $persistence = new SuspendingPersistence();
        $store = $this->runningStore($persistence);

        $holder = async(fn (): StepResult => $store->commitStep('step-a', new StopEvent(), new WorkflowState()));
        /** @var Suspension<null>|null $unwinding */
        $unwinding = null;
        $unwound = async(function () use ($store, &$unwinding): StepResult {
            // A Fiber has one suspension, so this is the one its wait for the turn uses.
            $unwinding = EventLoop::getSuspension();
            return $store->commitStep('step-b', new StopEvent(), new WorkflowState());
        });
        $next = async(fn (): StepResult => $store->commitStep('step-c', new StopEvent(), new WorkflowState()));

        // The holder is inside the backend; the other two wait in line.
        $this->letStartedFibersRun();
        $unwinding->throw(new RuntimeException('Unwound while waiting.'));

        $holder->await();
        $next->await();
        $this->assertNotNull($store->loadStep('step-c'));
        $this->assertNull($store->loadStep('step-b'));
        $this->expectExceptionMessage('Unwound while waiting.');
        $unwound->await();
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
