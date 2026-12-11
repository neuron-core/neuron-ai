<?php

declare(strict_types=1);

namespace NeuronAI\Tests\Workflow\Executor;

use Generator;
use NeuronAI\Agent\Interrupt\ApprovalRequest;
use NeuronAI\Tests\Support\ExecutorTestHelpers;
use NeuronAI\Tests\Workflow\Persistence\Stub\SuspendingPersistence;
use NeuronAI\Tests\Workflow\Executor\Stub\ContinuationNode;
use NeuronAI\Tests\Workflow\Executor\Stub\ImageFirstForkNode;
use NeuronAI\Tests\Workflow\Executor\Stub\ImageProcessNode;
use NeuronAI\Tests\Workflow\Executor\Stub\InterruptableBranchProcessing;
use NeuronAI\Tests\Workflow\Executor\Stub\InterruptableStep1TextProcessNode;
use NeuronAI\Tests\Workflow\Executor\Stub\InterruptableStep2TextProcessNode;
use NeuronAI\Tests\Workflow\Executor\Stub\InterruptableTextProcessNode;
use NeuronAI\Tests\Workflow\Executor\Stub\LinearInterruptNode;
use NeuronAI\Tests\Workflow\Executor\Stub\MergeNode;
use NeuronAI\Tests\Workflow\Executor\Stub\MergeWithContinuationNode;
use NeuronAI\Tests\Workflow\Executor\Stub\SummaryProcessNode;
use NeuronAI\Tests\Workflow\Executor\Stub\ThreeBranchImageFirstForkNode;
use NeuronAI\Tests\Workflow\Executor\Stub\ThreeBranchMergeNode;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Executor\AsyncBranchRunner;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\Persistence\InMemoryPersistence;
use NeuronAI\Workflow\Workflow;
use NeuronAI\Workflow\WorkflowState;
use NeuronAI\Workflow\WorkflowStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use stdClass;

use function Amp\delay;

class ParallelInterruptTest extends TestCase
{
    use ExecutorTestHelpers;

    public function test_parallel_interruptions_are_answered_one_at_a_time(): void
    {
        $fork = new class () extends Node {
            public function __invoke(StartEvent $event, WorkflowState $state): Stub\DocumentParallelEvent
            {
                return new Stub\DocumentParallelEvent([
                    'text' => new Stub\TextProcessEvent(),
                    'image' => new Stub\TextProcessEvent(),
                ]);
            }
        };

        $workflow = Workflow::make(workflowId: 'multi-suspension')
            ->addNodes([$fork, new InterruptableTextProcessNode(), new MergeNode()]);

        $first = $workflow->run();
        $this->assertSame(1, $first->getExecutionAttempt());
        $this->assertSame(1, $first->getInterruptRequest()->getId());

        $partial = $workflow->run(\NeuronAI\Workflow\Executor\ExecutionRequest::resume([]));
        $this->assertSame(2, $partial->getExecutionAttempt());
        $this->assertTrue($partial->isInterrupted());
        $this->assertSame(2, $partial->getInterruptRequest()->getId());

        $completed = $workflow->run(\NeuronAI\Workflow\Executor\ExecutionRequest::resume([]));

        $this->assertFalse($completed->isInterrupted());
        $this->assertSame(3, $completed->getExecutionAttempt());
    }

    public function test_named_signal_answers_only_the_current_interruption(): void
    {
        $fork = new class () extends Node {
            public function __invoke(StartEvent $event, WorkflowState $state): Stub\DocumentParallelEvent
            {
                return new Stub\DocumentParallelEvent([
                    'text' => new Stub\TextProcessEvent(),
                    'image' => new Stub\TextProcessEvent(),
                ]);
            }
        };

        $workflow = Workflow::make(workflowId: 'broadcast-signal')
            ->addNodes([$fork, new InterruptableTextProcessNode(), new MergeNode()]);

        $workflow->run();
        $state = $workflow->run(\NeuronAI\Workflow\Executor\ExecutionRequest::signal('approval'));

        $this->assertTrue($state->isInterrupted());
        $this->assertSame(2, $state->getInterruptRequest()->getId());
        $this->assertFalse($workflow->run(\NeuronAI\Workflow\Executor\ExecutionRequest::signal('approval'))->isInterrupted());
    }

    #[DataProvider('branchRunners')]
    public function test_partial_resume_does_not_rerun_unaddressed_interrupts(bool $async): void
    {
        $counter = new stdClass();
        $counter->runs = 0;

        $fork = new class () extends Node {
            public function __invoke(StartEvent $event, WorkflowState $state): Stub\DocumentParallelEvent
            {
                return new Stub\DocumentParallelEvent([
                    'text' => new Stub\TextProcessEvent(),
                    'image' => new Stub\TextProcessEvent(),
                ]);
            }
        };

        $node = new class ($counter) extends Node {
            public function __construct(protected stdClass $counter)
            {
            }

            public function __invoke(Stub\TextProcessEvent $event, WorkflowState $state): StopEvent
            {
                $this->counter->runs++;
                $this->interrupt(new ApprovalRequest('approval'));

                return new StopEvent($this->branchId);
            }
        };

        $workflow = Workflow::make(workflowId: 'selective-resume')
            ->addNodes([$fork, $node, new MergeNode()]);
        if ($async) {
            $workflow->setBranchRunner(new AsyncBranchRunner());
        }

        $workflow->run();
        $state = $workflow->run(\NeuronAI\Workflow\Executor\ExecutionRequest::resume([]));

        // Only the answered branch re-enters its node; the other asks once.
        $this->assertSame(3, $counter->runs);
        $this->assertSame(2, $state->getInterruptRequest()->getId());
    }

    /**
     * Both branches change control in the same moment, and each commit
     * suspends inside the backend: the second commit must start from the
     * control the first one wrote, not from the one both branches read.
     */
    public function test_concurrent_branch_interrupts_commit_through_a_suspending_backend(): void
    {
        $counter = new stdClass();
        $counter->runs = 0;

        $fork = new class () extends Node {
            public function __invoke(StartEvent $event, WorkflowState $state): Stub\DocumentParallelEvent
            {
                return new Stub\DocumentParallelEvent([
                    'text' => new Stub\TextProcessEvent(),
                    'image' => new Stub\ImageProcessEvent(),
                ]);
            }
        };

        // Both branches are inside their node before either commits.
        $text = new class ($counter) extends Node {
            public function __construct(protected stdClass $counter)
            {
            }

            public function __invoke(Stub\TextProcessEvent $event, WorkflowState $state): StopEvent
            {
                $this->counter->runs++;
                delay(0.01);
                $this->interrupt(new ApprovalRequest('approve text'));

                return new StopEvent('text');
            }
        };
        $image = new class ($counter) extends Node {
            public function __construct(protected stdClass $counter)
            {
            }

            public function __invoke(Stub\ImageProcessEvent $event, WorkflowState $state): StopEvent
            {
                $this->counter->runs++;
                delay(0.01);
                $this->interrupt(new ApprovalRequest('approve image'));

                return new StopEvent('image');
            }
        };

        $workflow = Workflow::make(workflowId: 'concurrent-interrupts')
            ->setPersistence(new SuspendingPersistence())
            ->setBranchRunner(new AsyncBranchRunner())
            ->addNodes([$fork, $text, $image, new MergeNode()]);

        $first = $workflow->run();
        $this->assertSame(2, $counter->runs);
        $this->assertSame(1, $first->getInterruptRequest()->getId());

        $second = $workflow->run(\NeuronAI\Workflow\Executor\ExecutionRequest::resume([]));
        $this->assertSame(3, $counter->runs);
        $this->assertSame(2, $second->getInterruptRequest()->getId());
        $this->assertNotSame($first->getInterruptRequest()->getMessage(), $second->getInterruptRequest()->getMessage());

        $completed = $workflow->run(\NeuronAI\Workflow\Executor\ExecutionRequest::resume([]));
        $this->assertFalse($completed->isInterrupted());
        $this->assertSame(4, $counter->runs);
        $this->assertTrue($completed->get('merge_node_executed'));
    }

    /**
     * The consumer leaves while a branch commits its interruption through a
     * suspending backend: the failure the discarded segment commits must
     * start from the control that commit wrote.
     *
     * Waiting for that commit switches Fibers while the discarded generator
     * is destroyed, which PHP allows only from 8.4.
     */
    #[RequiresPhp('>= 8.4')]
    public function test_a_discarded_segment_keeps_an_interruption_a_branch_commits_meanwhile(): void
    {
        $fork = new class () extends Node {
            public function __invoke(StartEvent $event, WorkflowState $state): Stub\DocumentParallelEvent
            {
                return new Stub\DocumentParallelEvent([
                    'text' => new Stub\TextProcessEvent(),
                    'image' => new Stub\ImageProcessEvent(),
                ]);
            }
        };
        $text = new class () extends Node {
            public function __invoke(Stub\TextProcessEvent $event, WorkflowState $state): Generator
            {
                yield new Stub\ChunkEvent('text');

                return new StopEvent('text');
            }
        };
        $image = new class () extends Node {
            public function __invoke(Stub\ImageProcessEvent $event, WorkflowState $state): StopEvent
            {
                $this->interrupt(new ApprovalRequest('approve image'));

                return new StopEvent('image');
            }
        };

        $workflow = Workflow::make(workflowId: 'discarded-during-commit')
            ->setPersistence(new SuspendingPersistence())
            ->setBranchRunner(new AsyncBranchRunner())
            ->addNodes([$fork, $text, $image, new MergeNode()]);

        // The text branch streams while the image branch's commit is suspended.
        $discarded = $workflow->events();
        while (!$discarded->current() instanceof Stub\ChunkEvent) {
            $discarded->next();
        }
        unset($discarded);

        $snapshot = $workflow->inspect();
        $this->assertSame(WorkflowStatus::Failed, $snapshot?->status);
        $this->assertSame('approve image', $snapshot->interrupt?->getMessage());

        $recovered = $workflow->run();
        $this->assertSame('approve image', $recovered->getInterruptRequest()?->getMessage());
    }

    /** @return array<string, array{bool}> */
    public static function branchRunners(): array
    {
        return ['sequential' => [false], 'async' => [true]];
    }

    public function test_interrupt_inside_branch_surfaces_request(): void
    {
        $workflow = Workflow::make(workflowId: 'test-resume-token')
            ->addNodes([
                new InterruptableBranchProcessing(),
                new InterruptableTextProcessNode(),
                new ImageProcessNode(),
                new MergeNode(),
            ]);

        $state = $this->execute($workflow);

        // The branch's pause surfaces on the workflow state, and the join node
        // (which runs only after all branches complete) did not execute.
        $this->assertTrue($state->isInterrupted());
        $this->assertSame('text branch needs approval', $state->getInterruptRequest()->getMessage());
        $this->assertFalse($state->has('merge_node_executed'));
    }

    public function test_parallel_resume_completes_all_branches(): void
    {
        // Durability: resume on a fresh executor sharing only persistence.
        $persistence = new InMemoryPersistence();

        $workflow = Workflow::make(workflowId: 'test-resume-token')
            ->addNodes([
                new InterruptableBranchProcessing(),
                new InterruptableTextProcessNode(),
                new ImageProcessNode(),
                new MergeNode(),
            ]);

        $request = $this->execute($workflow, $persistence)->getInterruptRequest();
        $this->assertNotNull($request);

        $resumed = Workflow::make(workflowId: 'test-resume-token')
            ->addNodes([
                new InterruptableBranchProcessing(),
                new InterruptableTextProcessNode(),
                new ImageProcessNode(),
                new MergeNode(),
            ]);

        $result = $this->resume($resumed, $persistence, []);

        $this->assertFalse($result->isInterrupted());
        $this->assertTrue($result->get('merge_node_executed'));
        $analysis = $result->get('analysis');
        $this->assertSame('TEXT_APPROVED', $analysis['text']);
        $this->assertSame('processed_image.jpg', $analysis['image']);
    }

    public function test_completed_branch_retained_across_interrupt(): void
    {
        // Image branch completes, then the text branch pauses. On resume the
        // already-completed image branch must still contribute its result —
        // proving completed branches are retained, not lost, across the pause.
        $workflow = Workflow::make(workflowId: 'test-resume-token')
            ->addNodes([
                new ImageFirstForkNode(),
                new InterruptableTextProcessNode(),
                new ImageProcessNode(),
                new MergeNode(),
            ]);

        $request = $this->execute($workflow)->getInterruptRequest();
        $this->assertNotNull($request);

        $result = $this->resume($workflow);

        $this->assertTrue($result->get('merge_node_executed'));
        $analysis = $result->get('analysis');
        $this->assertSame('TEXT_APPROVED', $analysis['text']);
        $this->assertSame('processed_image.jpg', $analysis['image']);
    }

    public function test_parallel_resume_continues_past_join_node(): void
    {
        $workflow = Workflow::make(workflowId: 'test-resume-token')
            ->addNodes([
                new InterruptableBranchProcessing(),
                new InterruptableTextProcessNode(),
                new ImageProcessNode(),
                new MergeWithContinuationNode(),
                new ContinuationNode(),
            ]);

        $request = $this->execute($workflow)->getInterruptRequest();
        $this->assertNotNull($request);

        $result = $this->resume($workflow);

        $this->assertTrue($result->get('merge_node_executed'));
        $this->assertTrue($result->get('continuation_node_executed'));
    }

    public function test_parallel_resume_with_three_branches(): void
    {
        $workflow = Workflow::make(workflowId: 'test-resume-token')
            ->addNodes([
                new ThreeBranchImageFirstForkNode(),
                new InterruptableTextProcessNode(),
                new ImageProcessNode(),
                new SummaryProcessNode(),
                new ThreeBranchMergeNode(),
            ]);

        $request = $this->execute($workflow)->getInterruptRequest();
        $this->assertNotNull($request);

        $result = $this->resume($workflow);

        $this->assertTrue($result->get('merge_node_executed'));
        $mergeResults = $result->get('merge_results');
        $this->assertSame('TEXT_APPROVED', $mergeResults['text']);
        $this->assertSame('processed_image.jpg', $mergeResults['image']);
        $this->assertSame('SUMMARY', $mergeResults['summary']);
    }

    public function test_re_interrupt_in_resumed_branch(): void
    {
        $workflow = Workflow::make(workflowId: 'test-resume-token')
            ->addNodes([
                new InterruptableBranchProcessing(),
                new InterruptableStep1TextProcessNode(),
                new InterruptableStep2TextProcessNode(),
                new ImageProcessNode(),
                new MergeNode(),
            ]);

        // First pause: step1 approval
        $request1 = $this->execute($workflow)->getInterruptRequest();
        $this->assertNotNull($request1);
        $this->assertSame('step1 approval', $request1->getMessage());

        // Resuming re-enters the branch and pauses again at step2
        $request2 = $this->resume($workflow)->getInterruptRequest();
        $this->assertNotNull($request2);
        $this->assertSame('step2 approval', $request2->getMessage());

        $result = $this->resume($workflow);
        $this->assertFalse($result->isInterrupted());
        $this->assertTrue($result->get('merge_node_executed'));
        $this->assertSame('TWO_STEP_APPROVED', $result->get('analysis')['text']);
    }

    public function test_linear_interrupt_surfaces_and_resumes(): void
    {
        // A non-parallel interrupt behaves the same way: surfaces on the state,
        // resumes through the request. (No parallel-specific metadata exists.)
        $workflow = Workflow::make(workflowId: 'test-linear-token')
            ->addNodes([new LinearInterruptNode()]);

        $request = $this->execute($workflow)->getInterruptRequest();
        $this->assertNotNull($request);
        $this->assertSame('linear interrupt', $request->getMessage());

        $result = $this->resume($workflow);
        $this->assertFalse($result->isInterrupted());
    }

    public function test_async_parallel_interrupt_surfaces_request(): void
    {
        $workflow = Workflow::make(workflowId: 'test-async-token')
            ->setBranchRunner(new AsyncBranchRunner())
            ->addNodes([
                new InterruptableBranchProcessing(),
                new InterruptableTextProcessNode(),
                new ImageProcessNode(),
                new MergeNode(),
            ]);

        $state = $this->execute($workflow);

        $this->assertTrue($state->isInterrupted());
        $this->assertSame('text branch needs approval', $state->getInterruptRequest()->getMessage());
    }

    public function test_async_parallel_resume_completes_all_branches(): void
    {
        $persistence = new InMemoryPersistence();

        $workflow = Workflow::make(workflowId: 'test-async-token')
            ->setBranchRunner(new AsyncBranchRunner())
            ->addNodes([
                new InterruptableBranchProcessing(),
                new InterruptableTextProcessNode(),
                new ImageProcessNode(),
                new MergeNode(),
            ]);

        $request = $this->execute($workflow, $persistence)->getInterruptRequest();
        $this->assertNotNull($request);

        $resumed = Workflow::make(workflowId: 'test-async-token')
            ->setBranchRunner(new AsyncBranchRunner())
            ->addNodes([
                new InterruptableBranchProcessing(),
                new InterruptableTextProcessNode(),
                new ImageProcessNode(),
                new MergeNode(),
            ]);

        $result = $this->resume($resumed, $persistence, []);

        $this->assertFalse($result->isInterrupted());
        $this->assertTrue($result->get('merge_node_executed'));
        $analysis = $result->get('analysis');
        $this->assertSame('TEXT_APPROVED', $analysis['text']);
        $this->assertSame('processed_image.jpg', $analysis['image']);
    }
}
