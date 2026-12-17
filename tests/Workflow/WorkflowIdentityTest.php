<?php

declare(strict_types=1);

namespace NeuronAI\Tests\Workflow;

use Closure;
use DateTimeInterface;
use NeuronAI\Agent\Interrupt\ApprovalRequest;
use NeuronAI\Exceptions\RunInFlightException;
use NeuronAI\Exceptions\StaleWorkflowRunException;
use NeuronAI\Exceptions\WorkflowException;
use NeuronAI\Tests\Support\ExecutorTestHelpers;
use NeuronAI\Tests\Workflow\Executor\Stub\IgnitionStartEvent;
use NeuronAI\Tests\Workflow\Executor\Stub\MemoizingNode;
use NeuronAI\Tests\Workflow\Stub\InterruptableNode;
use NeuronAI\Tests\Workflow\Stub\KeyedWorkflow;
use NeuronAI\Tests\Workflow\Stub\NodeOne;
use NeuronAI\Tests\Workflow\Stub\NodeThree;
use NeuronAI\Tests\Workflow\Stub\NodeTwo;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Executor\Ignition;
use NeuronAI\Workflow\Executor\WorkflowControl;
use NeuronAI\Workflow\Executor\ExecutionRequest;
use NeuronAI\Workflow\Interrupt\InterruptRequest;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\Persistence\InMemoryPersistence;
use NeuronAI\Workflow\Persistence\PhpSerializer;
use NeuronAI\Workflow\Workflow;
use NeuronAI\Workflow\WorkflowResources;
use NeuronAI\Workflow\WorkflowRunSnapshot;
use NeuronAI\Workflow\WorkflowState;
use NeuronAI\Workflow\WorkflowStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

use function date;
use function time;
use function iterator_to_array;
use function serialize;
use function str_repeat;

/**
 * Key-based identity: a run's durable records live in the partition named
 * by its workflow ID (the declared business key, or one bound by the caller), with the
 * ignition record as the generation head. One live run per workflow ID, enforced
 * by refusal, except that a dead generation (failed, or lease expired) is
 * swept by the next ignition; completion sweeps the whole partition, leaving
 * nothing behind.
 */
class WorkflowIdentityTest extends TestCase
{
    use ExecutorTestHelpers;

    /** @return iterable<string, array{Closure(Workflow): void}> */
    public static function verbs(): iterable
    {
        yield 'run, starting' => [static function (Workflow $workflow): void {
            $workflow->run();
        }];
        yield 'run, continuing' => [static function (Workflow $workflow): void {
            $workflow->run(ExecutionRequest::resume([]));
        }];
        yield 'events, before iteration' => [static function (Workflow $workflow): void {
            $workflow->events();
        }];
        yield 'inspect' => [static function (Workflow $workflow): void {
            $workflow->inspect();
        }];
        yield 'submitInputs' => [static function (Workflow $workflow): void {
            $workflow->submitInputs([]);
        }];
        yield 'acknowledge' => [static function (Workflow $workflow): void {
            $workflow->acknowledge('run_1');
        }];
        yield 'abandon' => [static function (Workflow $workflow): void {
            $workflow->abandon();
        }];
    }

    /**
     * The framework never makes up an address: a generated one would be
     * retained by the instance and shared by every later caller.
     *
     * @param Closure(Workflow): void $verb
     */
    #[DataProvider('verbs')]
    public function test_unbound_workflow_refuses_the_call_without_binding_or_persisting(Closure $verb): void
    {
        $persistence = new InMemoryPersistence();
        $before = serialize($persistence);
        $workflow = Workflow::make()->setPersistence($persistence)
            ->addNodes([new NodeOne(), new InterruptableNode(), new NodeThree()]);

        try {
            $verb($workflow);
            self::fail('An unbound workflow has no run to address.');
        } catch (WorkflowException $error) {
            self::assertSame('This workflow has no workflow ID: bind one with setWorkflowId() first.', $error->getMessage());
        }

        self::assertNull($workflow->getWorkflowId());
        self::assertSame($before, serialize($persistence));

        $state = $workflow->setWorkflowId('workflow_1')->run();

        self::assertTrue($state->isInterrupted());
        self::assertSame('workflow_1', $state->getWorkflowId());
    }

    public function test_a_declared_workflow_id_counts_as_bound(): void
    {
        $workflow = KeyedWorkflow::make()->withDeclaredWorkflowId('workflow_1');

        // No run holds the ID yet: inspection answers instead of refusing.
        self::assertNull($workflow->inspect());
        self::assertSame('workflow_1', $workflow->run()->getWorkflowId());
    }

    public function test_for_returns_a_bound_copy_and_leaves_the_receiver_untouched(): void
    {
        $definition = Workflow::make()->setPersistence(new InMemoryPersistence())
            ->addNodes([new NodeOne(), new InterruptableNode(), new NodeThree()]);

        $first = $definition->for('workflow_1');
        $second = $definition->for('workflow_2');

        self::assertNotSame($definition, $first);
        self::assertNull($definition->getWorkflowId());
        self::assertTrue($first->run()->isInterrupted());
        self::assertTrue($second->run()->isInterrupted());
        self::assertNotSame($first->inspect()?->runId, $second->inspect()?->runId);

        // A later copy continues the run another copy started.
        $state = $definition->for('workflow_1')->run(ExecutionRequest::resume([]));
        self::assertSame(WorkflowStatus::Completed, $state->getStatus());
        self::assertSame('workflow_1', $state->getWorkflowId());

        // A bound receiver stays bound; its copy takes the new ID.
        self::assertSame('workflow_3', $first->for('workflow_3')->getWorkflowId());
        self::assertSame('workflow_1', $first->getWorkflowId());
    }

    public function test_a_declared_workflow_id_accepts_only_copies_for_itself(): void
    {
        $keyed = KeyedWorkflow::make()->withDeclaredWorkflowId('workflow_1');

        self::assertSame('workflow_1', $keyed->for('workflow_1')->getWorkflowId());

        $this->expectException(WorkflowException::class);
        $keyed->for('workflow_2');
    }

    public function test_copies_share_what_the_definition_holds_and_build_the_rest_themselves(): void
    {
        $definition = KeyedWorkflow::make();

        // The default persistence comes from a hook, so each copy builds its own.
        $definition->for('workflow_1')->run();
        self::assertNull($definition->for('workflow_1')->inspect());

        // A store set on the definition is shared by every copy.
        $definition->setPersistence(new InMemoryPersistence());
        $definition->for('workflow_1')->run();
        self::assertSame(WorkflowStatus::Suspended, $definition->for('workflow_1')->inspect()?->status);
    }

    public function test_configuring_a_copy_leaves_the_definition_untouched(): void
    {
        $definition = KeyedWorkflow::make()->setPersistence(new InMemoryPersistence());
        $copy = $definition->for('workflow_1')->setPersistence(new InMemoryPersistence());

        $copy->run();

        self::assertSame(WorkflowStatus::Suspended, $copy->inspect()?->status);
        self::assertNull($definition->for('workflow_1')->inspect());
    }

    public function test_the_run_is_admitted_under_the_bound_workflow_id_before_resources_are_built(): void
    {
        $workflow = Workflow::make()->addNode(new MemoizingNode());
        $workflow->setResources(function () use ($workflow): WorkflowResources {
            // Resources are built after admission, so the run is found under the bound address.
            self::assertSame(WorkflowStatus::Running, $workflow->inspect()?->status);
            self::assertSame('workflow_1', $workflow->getWorkflowId());
            return new WorkflowResources();
        });
        $workflow->setWorkflowId('workflow_1');
        $stream = $workflow->events(ExecutionRequest::start());
        self::assertSame('workflow_1', $workflow->getWorkflowId());

        iterator_to_array($stream);
        self::assertSame($stream->getReturn()->getWorkflowId(), $workflow->getWorkflowId());
    }

    public function test_setter_binds_once_and_preserves_identity_after_rejection(): void
    {
        $workflow = Workflow::make();
        self::assertSame($workflow, $workflow->setWorkflowId('conversation'));
        $workflow->setWorkflowId('conversation');
        try {
            $workflow->setWorkflowId('other');
            self::fail('An instance cannot change its workflow identity.');
        } catch (WorkflowException) {
            self::assertSame('conversation', $workflow->getWorkflowId());
        }
    }

    public function test_invalid_identity_is_refused_before_persistence(): void
    {
        $persistence = new InMemoryPersistence();
        $before = serialize($persistence);
        foreach (['', '__reserved', "invalid\naddress", str_repeat('a', 256)] as $id) {
            try {
                Workflow::make()->setWorkflowId($id)->setPersistence($persistence)->addNode(new MemoizingNode())->run();
                self::fail('Invalid identity should be rejected.');
            } catch (WorkflowException $e) {
                self::assertStringContainsString('Invalid workflow ID', $e->getMessage());
            }
        }
        self::assertSame($before, serialize($persistence));
    }

    public function test_setter_respects_the_subclass_declared_identity(): void
    {
        $workflow = KeyedWorkflow::make()->withDeclaredWorkflowId('declared');
        $this->expectException(WorkflowException::class);
        $this->expectExceptionMessage("This workflow is bound to 'declared' and cannot be re-pointed to 'other'.");
        $workflow->setWorkflowId('other');
    }

    public function test_records_live_under_the_declared_workflow_id(): void
    {
        $persistence = new InMemoryPersistence();
        $workflow = KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1');

        $state = $this->execute($workflow, $persistence);

        $this->assertTrue($state->isInterrupted());
        $this->assertSame('thread_1', $workflow->getWorkflowId());
        $this->assertNotNull($persistence->get('thread_1', '__ignition'));
        $this->assertNotNull($workflow->inspect()?->runId);
    }

    public function test_blank_instance_continues_by_workflow_id(): void
    {
        $persistence = new InMemoryPersistence();
        $suspended = KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1');
        $this->execute($suspended, $persistence);

        // The continuation holds the business key only — no other handle.
        $resumed = KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1');
        $state = $this->resume($resumed, $persistence, []);

        $this->assertFalse($state->isInterrupted());
        $this->assertSame('completed', $state->get('received_feedback'));
        $this->assertTrue($state->get('node_three_executed'));
        $this->assertSame($suspended->inspect()?->runId, $resumed->inspect()?->runId);
    }

    public function test_inputless_resume_keeps_an_unanswered_interruption(): void
    {
        $persistence = new InMemoryPersistence();
        $workflow = KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1');
        $first = $this->execute($workflow, $persistence);

        $duplicate = KeyedWorkflow::make()
            ->withDeclaredWorkflowId('thread_1')
            ->setPersistence($persistence)->run(\NeuronAI\Workflow\Executor\ExecutionRequest::resume());

        $this->assertSame($first->getExecutionAttempt(), $duplicate->getExecutionAttempt());
        $this->assertTrue($duplicate->isInterrupted());
        $this->assertTrue($duplicate->get('node_one_executed'));
        $this->assertTrue($duplicate->get('interruptable_node_executed'));
    }

    public function test_a_reply_without_an_interruption_preserves_the_failed_run(): void
    {
        $persistence = new InMemoryPersistence();
        $crashingNode = new class () extends Node {
            public function __invoke(StartEvent $event, WorkflowState $state): StopEvent
            {
                throw new RuntimeException('crash');
            }
        };

        try {
            Workflow::make('failed-run')->setPersistence($persistence)->addNode($crashingNode)->run();
            $this->fail('The workflow should fail.');
        } catch (RuntimeException) {
        }

        $before = serialize($persistence);
        try {
            Workflow::make('failed-run')
            ->setPersistence($persistence)
            ->addNode(new NodeOne())->run(\NeuronAI\Workflow\Executor\ExecutionRequest::resume([]));

            $this->fail('There is no interruption to answer.');
        } catch (WorkflowException) {
            $this->assertSame($before, serialize($persistence));
        }
    }

    public function test_matching_run_fence_continues_the_expected_generation(): void
    {
        $persistence = new InMemoryPersistence();
        $suspended = KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1');
        $suspendedRecord = new \NeuronAI\Tests\Support\ExecutionRecorder($suspended);
        $this->execute($suspended, $persistence);

        $resumed = KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1');
        $resumedRecord = new \NeuronAI\Tests\Support\ExecutionRecorder($resumed);
        $state = $this->resume(
            $resumed,
            $persistence,
            [],
            expectedRunId: $suspendedRecord->context?->runId,
        );

        $this->assertFalse($state->isInterrupted());
        $this->assertSame($suspendedRecord->context?->runId, $resumedRecord->context?->runId);
    }

    public function test_foreign_run_fence_is_rejected_without_mutation(): void
    {
        $persistence = new InMemoryPersistence();
        $suspended = KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1');
        $this->execute($suspended, $persistence);
        $ignition = $persistence->get('thread_1', '__ignition');
        $control = $persistence->get('thread_1', '__control');

        try {
            $this->resume(
                KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1'),
                $persistence,
                [],
                expectedRunId: 'run_foreign',
            );
            $this->fail('A stale generation should not be resumed.');
        } catch (StaleWorkflowRunException $e) {
            $this->assertSame('thread_1', $e->workflowId);
            $this->assertSame('run_foreign', $e->expectedRunId);
            $this->assertSame($suspended->inspect()?->runId, $e->actualRunId);
        }

        $this->assertSame($ignition, $persistence->get('thread_1', '__ignition'));
        $this->assertSame($control, $persistence->get('thread_1', '__control'));
    }

    public function test_missing_expected_generation_is_reported_as_stale(): void
    {
        try {
            $this->resume(
                KeyedWorkflow::make()->withDeclaredWorkflowId('thread_missing'),
                new InMemoryPersistence(),
                [],
                expectedRunId: 'run_missing',
            );
            $this->fail('A missing expected generation should be stale.');
        } catch (StaleWorkflowRunException $e) {
            $this->assertSame('thread_missing', $e->workflowId);
            $this->assertSame('run_missing', $e->expectedRunId);
            $this->assertNull($e->actualRunId);
        }
    }

    public function test_ignition_refuses_a_suspended_generation_and_names_its_wait(): void
    {
        $persistence = new InMemoryPersistence();
        $suspended = KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1');
        $suspendedRecord = new \NeuronAI\Tests\Support\ExecutionRecorder($suspended);
        $this->execute($suspended, $persistence);

        try {
            $this->execute(KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1'), $persistence);
            $this->fail('A suspended generation should refuse a fresh ignition.');
        } catch (RunInFlightException $e) {
            $this->assertSame('thread_1', $e->workflowId);
            $this->assertSame($suspendedRecord->context?->runId, $e->runId);
            $this->assertSame(WorkflowStatus::Suspended, $e->status);
            $this->assertSame(1, $e->executionAttempt);
            $this->assertNull($e->leaseExpiresAt);
            $this->assertInstanceOf(ApprovalRequest::class, $e->interrupt);
            $this->assertStringContainsString(
                "run '{$suspendedRecord->context?->runId}' (attempt 1) is suspended, waiting on #1 wait_for_event 'approval'.",
                $e->getMessage(),
            );
            $this->assertStringContainsString('ExecutionRequest::resume', $e->getMessage());
        }
    }

    public function test_completion_sweeps_the_partition_and_frees_the_workflow_id(): void
    {
        $persistence = new InMemoryPersistence();
        $first = KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1');
        $firstRecord = new \NeuronAI\Tests\Support\ExecutionRecorder($first);
        $this->execute($first, $persistence);
        $this->resume(KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1'), $persistence, []);

        // Nothing survives completion — no ignition, no orphan of any kind.
        $this->assertNull($persistence->get('thread_1', '__ignition'));

        // The workflow ID is free: a new run ignites with a fresh generation.
        $second = KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1');
        $secondRecord = new \NeuronAI\Tests\Support\ExecutionRecorder($second);
        $state = $this->execute($second, $persistence);

        $this->assertTrue($state->isInterrupted());
        $this->assertSame('thread_1', $second->getWorkflowId());
        $this->assertNotSame($firstRecord->context?->runId, $secondRecord->context?->runId);
    }

    public function test_retained_completion_is_replayable_until_acknowledged(): void
    {
        $persistence = new InMemoryPersistence();
        $workflow = Workflow::make('retained-completion')
            ->setPersistence($persistence)
            ->retainCompletionUntilAcknowledged()
            ->addNodes([new NodeOne(), new NodeTwo(), new NodeThree()]);

        $completed = $workflow->run();
        $runId = (string) $workflow->inspect()?->runId;

        $this->assertSame(WorkflowStatus::Completed, $completed->getStatus());
        $this->assertNotNull($persistence->get('retained-completion', '__control'));
        $this->assertNotNull($persistence->get('retained-completion', '__ignition'));

        $retry = Workflow::make('retained-completion')->setPersistence($persistence);
        $replayed = $retry->run(\NeuronAI\Workflow\Executor\ExecutionRequest::resume(null, expectedRunId: $runId));

        $this->assertSame($completed->all(), $replayed->all());
        $retry->acknowledge($runId);
        $this->assertNull($persistence->get('retained-completion', '__control'));
        $this->assertNull($persistence->get('retained-completion', '__ignition'));
    }

    public function test_resume_on_a_completed_workflow_id_throws(): void
    {
        $persistence = new InMemoryPersistence();
        $this->execute(KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1'), $persistence);
        $this->resume(KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1'), $persistence, []);

        $this->expectException(WorkflowException::class);
        $this->expectExceptionMessage("No run in flight for workflow ID 'thread_1'");

        $this->resume(KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1'), $persistence, []);
    }

    public function test_resume_on_an_unknown_workflow_id_throws(): void
    {
        $this->expectException(WorkflowException::class);
        $this->expectExceptionMessage("No run in flight for workflow ID 'thread_unknown'");

        $this->resume(
            KeyedWorkflow::make()->withDeclaredWorkflowId('thread_unknown'),
            new InMemoryPersistence(),
            [],
        );
    }

    public function test_declared_and_explicit_workflow_id_conflict_throws(): void
    {
        $this->expectException(WorkflowException::class);
        $this->expectExceptionMessage("Misidentified run: the workflow declares workflow ID 'thread_1' but was given 'thread_2'");

        $this->execute(
            KeyedWorkflow::make(workflowId: 'thread_2')->withDeclaredWorkflowId('thread_1'),
            new InMemoryPersistence(),
        );
    }

    public function test_reserved_and_empty_workflow_ids_throw(): void
    {
        foreach (['__reserved', ''] as $invalid) {
            try {
                $this->execute(
                    KeyedWorkflow::make()->withDeclaredWorkflowId($invalid),
                    new InMemoryPersistence(),
                );
                $this->fail("Workflow ID '{$invalid}' should have been rejected.");
            } catch (WorkflowException $e) {
                $this->assertStringContainsString('Invalid workflow ID', $e->getMessage());
            }
        }
    }

    public function test_bare_resume_revives_without_delivering_an_answer(): void
    {
        $persistence = new InMemoryPersistence();
        $this->execute(KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1'), $persistence);

        // Null payload: the suspended step re-runs, receives nothing, and
        // re-emits its request — the run is still waiting, which is the truth.
        $revived = KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1');
        $state = $this->resume($revived, $persistence, null);

        $this->assertTrue($state->isInterrupted());
        $this->assertInstanceOf(InterruptRequest::class, $state->getInterruptRequest());
        $this->assertNull($state->get('received_feedback'));

        // The run stays continuable: an actual answer completes it.
        $state = $this->resume(
            KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1'),
            $persistence,
            [],
        );
        $this->assertFalse($state->isInterrupted());
        $this->assertSame('completed', $state->get('received_feedback'));
    }

    public function test_empty_array_delivers_an_empty_answer(): void
    {
        $persistence = new InMemoryPersistence();
        $this->execute(KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1'), $persistence);

        // [] is not null: it reaches the waiting step as a delivered answer.
        $state = $this->resume(
            KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1'),
            $persistence,
            [],
        );

        $this->assertFalse($state->isInterrupted());
        $this->assertSame('completed', $state->get('received_feedback'));
    }

    public function test_bound_workflow_id_is_the_continuation_handle(): void
    {
        $persistence = new InMemoryPersistence();
        $workflow = Workflow::make()->setWorkflowId('workflow_1')
            ->addNodes([new NodeOne(), new InterruptableNode(), new NodeThree()]);
        $state = $this->execute($workflow, $persistence);

        $workflowId = $state->getWorkflowId();
        $this->assertSame($workflowId, $workflow->getWorkflowId());
        $this->assertNotNull($workflowId);

        $resumed = Workflow::make($workflowId)
            ->addNodes([new NodeOne(), new InterruptableNode(), new NodeThree()]);
        $state = $this->resume($resumed, $persistence, []);

        $this->assertFalse($state->isInterrupted());
        $this->assertSame($workflowId, $resumed->getWorkflowId());
    }

    public function test_mismatched_control_and_ignition_generations_are_rejected(): void
    {
        $persistence = new InMemoryPersistence();
        $suspended = KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1');
        $this->execute($suspended, $persistence);

        // Corrupt the immutable envelope without changing the authoritative
        // control record. Normal commits create both together atomically.
        $expected = $persistence->get('thread_1', '__control');
        $this->assertNotNull($expected);
        $persistence->writeIfUnchanged(
            'thread_1',
            '__control',
            $expected,
            ['__ignition' => (new PhpSerializer())->serialize(new Ignition('run_foreign', new StartEvent()))],
        );

        $this->expectException(WorkflowException::class);
        $this->expectExceptionMessage('mismatched __control and __ignition generations');

        // Answered directly: inspecting first would already refuse the corrupt run.
        KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1')->setPersistence($persistence)->run(ExecutionRequest::resume([]));
    }

    public function test_stale_owner_cannot_write_or_sweep_a_successor(): void
    {
        $persistence = new InMemoryPersistence();
        $serializer = new PhpSerializer();

        // The node simulates a takeover happening mid-run: by the time this
        // run completes, the generation head names someone else.
        $hijacked = new class ($persistence, $serializer) extends Node {
            public function __construct(
                protected InMemoryPersistence $persistence,
                protected PhpSerializer $serializer,
            ) {
            }

            public function __invoke(StartEvent $event, WorkflowState $state): StopEvent
            {
                $expected = $this->persistence->get('thread_1', '__control');
                if ($expected === null) {
                    throw new WorkflowException('The simulated owner has no control record.');
                }

                $this->persistence->writeIfUnchanged(
                    'thread_1',
                    '__control',
                    $expected,
                    [
                        '__ignition' => $this->serializer->serialize(new Ignition('run_successor', new StartEvent())),
                        '__control' => $this->serializer->serialize(new WorkflowControl(
                            'run_successor',
                            WorkflowStatus::Running,
                        )),
                    ],
                );

                return new StopEvent();
            }
        };

        $workflow = Workflow::make('thread_1')->addNode($hijacked);
        try {
            $this->execute($workflow, $persistence);
            $this->fail('The stale owner should lose its conditional step write.');
        } catch (WorkflowException $e) {
            $this->assertStringContainsString('Stale execution attempt', $e->getMessage());
        }

        // The fenced sweep held: the successor's head record survives, the
        // zombie's own step record is left as inert garbage, and the
        // successor's coordination state was not dropped.
        $head = $serializer->unserialize((string) $persistence->get('thread_1', '__ignition'));
        $this->assertInstanceOf(Ignition::class, $head);
        $this->assertSame('run_successor', $head->runId);
        $this->assertNull($persistence->get('thread_1', $this->stepKey($workflow, $hijacked::class . '-0')));
    }

    public function test_state_carries_execution_metadata_outside_application_data(): void
    {
        $persistence = new InMemoryPersistence();
        $workflow = KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1');

        $state = $this->execute($workflow, $persistence);

        $this->assertFalse($state->has('__workflowId'));
        $this->assertFalse($state->has('__runId'));
        $this->assertFalse($state->has('__executionAttempt'));
        $this->assertSame('thread_1', $state->getWorkflowId());
        $this->assertSame($workflow->inspect()?->runId, $state->getRunId());
        $this->assertSame(1, $state->getExecutionAttempt());
    }

    public function test_ignition_supersedes_a_failed_generation(): void
    {
        $persistence = new InMemoryPersistence();
        $crashed = Workflow::make('thread_1')->addNodes([new MemoizingNode(shouldCrash: true)]);
        $crashedRecord = new \NeuronAI\Tests\Support\ExecutionRecorder($crashed);
        try {
            $this->execute($crashed, $persistence);
            $this->fail('The workflow should fail.');
        } catch (RuntimeException) {
        }
        $failedStepKey = $this->stepKey($crashed, MemoizingNode::class . '-0') . '::expensive_op';
        $this->assertNotNull($persistence->get('thread_1', $failedStepKey));

        // A new run at the same key is a deliberate statement: the dead
        // generation is swept and replaced, not replayed.
        $fresh = KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1');
        $freshRecord = new \NeuronAI\Tests\Support\ExecutionRecorder($fresh);
        $this->configure($fresh, $persistence);
        iterator_to_array($fresh->events(ExecutionRequest::start()));
        $state = $freshRecord->state;

        $this->assertTrue($state->isInterrupted());
        $this->assertNotSame($crashedRecord->context?->runId, $freshRecord->context?->runId);
        $this->assertNull($persistence->get('thread_1', $failedStepKey));
        $this->assertSame($freshRecord->context?->runId, $this->loadControl($persistence)->runId);
    }

    public function test_failed_generation_stays_replayable_by_inputless_continuation(): void
    {
        $persistence = new InMemoryPersistence();
        $attempts = 0;
        $flaky = new class (function () use (&$attempts): bool {
            return $attempts++ === 0;
        }) extends Node {
            public function __construct(protected Closure $shouldCrash)
            {
            }

            public function __invoke(StartEvent $event, WorkflowState $state): StopEvent
            {
                if (($this->shouldCrash)()) {
                    throw new RuntimeException('transient');
                }

                $state->set('recovered', true);
                return new StopEvent();
            }
        };

        $crashed = Workflow::make('thread_1')->addNode($flaky);
        try {
            $this->execute($crashed, $persistence);
            $this->fail('The workflow should fail.');
        } catch (RuntimeException) {
        }

        // Recovery keeps the generation: same run ID, only the failed step runs again.
        $recovered = Workflow::make('thread_1')->addNode($flaky)->setPersistence($persistence);
        $state = $recovered->run(\NeuronAI\Workflow\Executor\ExecutionRequest::resume());

        $this->assertSame(WorkflowStatus::Completed, $state->getStatus());
        $this->assertTrue($state->get('recovered'));
        $this->assertSame($crashed->inspect()?->runId, $recovered->inspect()?->runId);
        $this->assertNull($persistence->get('thread_1', '__control'));
    }

    /** @return iterable<string, array{Closure(Workflow): mixed}> */
    public static function recoveringStartsForAnotherReport(): iterable
    {
        yield 'an explicit recovering start' => [static fn (Workflow $workflow): mixed => $workflow->run(
            ExecutionRequest::start(new IgnitionStartEvent('B'), recoverFailed: true),
        )];
        yield 'a bare run with that report as start event' => [
            static fn (Workflow $workflow): mixed => $workflow->setStartEvent(new IgnitionStartEvent('B'))->run(),
        ];
    }

    #[DataProvider('recoveringStartsForAnotherReport')]
    public function test_a_recovering_start_for_another_input_is_refused_and_keeps_the_failed_run(Closure $startReportB): void
    {
        $persistence = new InMemoryPersistence();
        $log = (object) ['reports' => [], 'crash' => true];
        $failed = $this->failReport($persistence, $log, 'A');

        try {
            $startReportB($this->reportWorkflow($persistence, $log));
            $this->fail('A start for report B must not finish report A.');
        } catch (RunInFlightException $e) {
            $this->assertSame($failed->runId, $e->runId);
            $this->assertSame(WorkflowStatus::Failed, $e->status);
            $this->assertStringContainsString("run(ExecutionRequest::resume(null, '{$failed->runId}', 1))", $e->getMessage());
            $this->assertStringContainsString("abandon('{$failed->runId}', 1)", $e->getMessage());
        }

        $this->assertSame(['A'], $log->reports);
        $this->assertSame(WorkflowStatus::Failed, $this->reportWorkflow($persistence, $log)->inspect()?->status);
    }

    public function test_a_recovering_start_with_the_same_input_recovers_the_failed_run(): void
    {
        $persistence = new InMemoryPersistence();
        $log = (object) ['reports' => [], 'crash' => true];
        $failed = $this->failReport($persistence, $log, 'A');

        $state = $this->reportWorkflow($persistence, $log)
            ->run(ExecutionRequest::start(new IgnitionStartEvent('A'), recoverFailed: true));

        $this->assertSame('A', $state->get('report'));
        $this->assertSame($failed->runId, $state->getRunId());
        $this->assertSame(['A', 'A'], $log->reports);
    }

    public function test_ignition_refuses_a_running_generation_without_a_lease(): void
    {
        // Without a lease deadline nothing distinguishes a crashed process
        // from a live one, so the safeguard stays.
        $persistence = new InMemoryPersistence();
        $this->seedRunningGeneration($persistence, leaseExpiresAt: null);

        try {
            $this->execute(KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1'), $persistence);
            $this->fail('An unleased running generation should refuse a fresh ignition.');
        } catch (RunInFlightException $e) {
            $this->assertSame('run_stale', $e->runId);
            $this->assertSame(WorkflowStatus::Running, $e->status);
            $this->assertNull($e->leaseExpiresAt);
            $this->assertStringContainsString("run 'run_stale' (attempt 1) is marked running with no lease", $e->getMessage());
            $this->assertStringContainsString('setLeaseTimeout()', $e->getMessage());
        }
    }

    public function test_ignition_refuses_a_running_generation_with_a_fresh_lease(): void
    {
        $persistence = new InMemoryPersistence();
        $leaseExpiresAt = time() + 300;
        $this->seedRunningGeneration($persistence, leaseExpiresAt: $leaseExpiresAt);

        try {
            $this->execute(KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1'), $persistence);
            $this->fail('A freshly leased running generation should refuse a fresh ignition.');
        } catch (RunInFlightException $e) {
            $this->assertSame(WorkflowStatus::Running, $e->status);
            $this->assertSame($leaseExpiresAt, $e->leaseExpiresAt);
            $this->assertStringContainsString(
                'is executing and holds a lease until ' . date(DateTimeInterface::ATOM, $leaseExpiresAt),
                $e->getMessage(),
            );
        }
    }

    public function test_ignition_supersedes_a_running_generation_with_an_expired_lease(): void
    {
        $persistence = new InMemoryPersistence();
        $this->seedRunningGeneration($persistence, leaseExpiresAt: time() - 1);

        $fresh = KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1');
        $freshRecord = new \NeuronAI\Tests\Support\ExecutionRecorder($fresh);
        $state = $this->execute($fresh, $persistence);

        $this->assertTrue($state->isInterrupted());
        $this->assertNotSame('run_stale', $freshRecord->context?->runId);
        $this->assertSame($freshRecord->context?->runId, $this->loadControl($persistence)->runId);
    }

    public function test_ignition_refuses_a_retained_completed_generation(): void
    {
        $persistence = new InMemoryPersistence();
        $nodes = fn (): array => [new NodeOne(), new NodeTwo(), new NodeThree()];
        $completed = Workflow::make('thread_1')
            ->setPersistence($persistence)
            ->retainCompletionUntilAcknowledged()
            ->addNodes($nodes());
        $completedRecord = new \NeuronAI\Tests\Support\ExecutionRecorder($completed);
        $completed->run();

        try {
            Workflow::make('thread_1')->setPersistence($persistence)->addNodes($nodes())->run();
            $this->fail('A retained completion should refuse a fresh ignition.');
        } catch (RunInFlightException $e) {
            $this->assertSame($completedRecord->context?->runId, $e->runId);
            $this->assertSame(WorkflowStatus::Completed, $e->status);
            $this->assertStringContainsString("acknowledge('{$completedRecord->context?->runId}')", $e->getMessage());
        }
    }

    public function test_ignition_loses_the_sweep_to_a_concurrent_recovery_claim(): void
    {
        $serializer = new PhpSerializer();
        $persistence = new class ($serializer) extends InMemoryPersistence {
            public function __construct(protected PhpSerializer $serializer)
            {
            }

            public function deleteIfUnchanged(string $partition, string $conditionKey, string $expectedValue): bool
            {
                // A recovery worker claims the failed generation between the
                // igniter's read of __control and its sweep.
                $control = $this->serializer->unserialize($expectedValue);
                if ($control instanceof WorkflowControl) {
                    $this->storage[$partition][$conditionKey] = $this->serializer->serialize($control->claim(null));
                }

                return parent::deleteIfUnchanged($partition, $conditionKey, $expectedValue);
            }
        };

        $crashed = Workflow::make('thread_1')->addNodes([new MemoizingNode(shouldCrash: true)]);
        $crashedRecord = new \NeuronAI\Tests\Support\ExecutionRecorder($crashed);
        try {
            $this->execute($crashed, $persistence);
            $this->fail('The workflow should fail.');
        } catch (RuntimeException) {
        }

        // The refusal reports the generation as it was read for the sweep
        // decision, and says the sweep lost; no second read is made.
        try {
            $fresh = $this->configure(KeyedWorkflow::make()->withDeclaredWorkflowId('thread_1'), $persistence);
            iterator_to_array($fresh->events(ExecutionRequest::start()));
            $this->fail('The igniter should lose the fenced sweep.');
        } catch (RunInFlightException $e) {
            $this->assertSame($crashedRecord->context?->runId, $e->runId);
            $this->assertSame(WorkflowStatus::Failed, $e->status);
            $this->assertSame(1, $e->executionAttempt);
            $this->assertStringContainsString(
                'If a concurrent process changed it while this start was superseding it, retry the start.',
                $e->getMessage(),
            );
        }

        // The claimant keeps the generation: same run ID, advanced attempt.
        $control = $this->loadControl($persistence);
        $this->assertSame($crashedRecord->context?->runId, $control->runId);
        $this->assertSame(2, $control->executionAttempt);
    }

    /**
     * A report workflow keyed by customer, whose only step fails the first time.
     */
    protected function reportWorkflow(InMemoryPersistence $persistence, stdClass $log): Workflow
    {
        return Workflow::make('customer-42')->setPersistence($persistence)->addNode(new class ($log) extends Node {
            public function __construct(protected stdClass $log)
            {
            }

            public function __invoke(IgnitionStartEvent $event, WorkflowState $state): StopEvent
            {
                $this->log->reports[] = $event->message;
                if ($this->log->crash) {
                    $this->log->crash = false;
                    throw new RuntimeException('Renderer timed out');
                }

                $state->set('report', $event->message);
                return new StopEvent();
            }
        });
    }

    protected function failReport(InMemoryPersistence $persistence, stdClass $log, string $report): WorkflowRunSnapshot
    {
        try {
            $this->reportWorkflow($persistence, $log)->run(ExecutionRequest::start(new IgnitionStartEvent($report)));
            $this->fail("Report {$report} should fail.");
        } catch (RuntimeException) {
        }

        $failed = $this->reportWorkflow($persistence, $log)->inspect();
        $this->assertInstanceOf(WorkflowRunSnapshot::class, $failed);

        return $failed;
    }

    protected function seedRunningGeneration(InMemoryPersistence $persistence, ?int $leaseExpiresAt): void
    {
        $serializer = new PhpSerializer();
        $persistence->initializeIfAbsent(
            'thread_1',
            '__control',
            $serializer->serialize(new WorkflowControl('run_stale', WorkflowStatus::Running, leaseExpiresAt: $leaseExpiresAt)),
            ['__ignition' => $serializer->serialize(new Ignition('run_stale', new StartEvent()))],
        );
    }

    protected function loadControl(InMemoryPersistence $persistence): WorkflowControl
    {
        $raw = $persistence->get('thread_1', '__control');
        $control = $raw === null ? null : (new PhpSerializer())->unserialize($raw);
        $this->assertInstanceOf(WorkflowControl::class, $control);

        return $control;
    }
}
