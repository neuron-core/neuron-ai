<?php

declare(strict_types=1);

namespace NeuronAI\Tests\Agent;

use NeuronAI\Agent\Agent;
use NeuronAI\Chat\History\ChatHistory;
use NeuronAI\Chat\History\FileMessageStore;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\InputTranslationException;
use NeuronAI\Exceptions\StaleWorkflowRunException;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Tests\Agent\Stub\CountingTool;
use NeuronAI\Tools\FrontendTool;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolInterface;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Workflow\Persistence\FilePersistence;
use PHPUnit\Framework\TestCase;

use function array_map;
use function end;
use function glob;
use function is_dir;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;

/**
 * Canceling a turn that waits for a tool call's approval or external result,
 * from another process: the run ends for good without another model call, the
 * thread is free, and the history answers every call of the batch, so a new
 * turn starts on a consistent conversation. Every step builds a blank,
 * file-backed Agent: only the thread ID and the directory are shared.
 */
class AgentCancelTest extends TestCase
{
    protected string $directory;

    protected FakeAIProvider $provider;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'neuron_cancel_' . uniqid();
        mkdir($this->directory);
        CountingTool::reset();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->directory)) {
            array_map(unlink(...), glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: []);
            rmdir($this->directory);
        }
    }

    protected function agent(ToolInterface ...$tools): Agent
    {
        return Agent::make(workflowId: 'thread')
            ->setMessageStore(new FileMessageStore($this->directory))
            ->setAiProvider($this->provider)
            ->setPersistence(new FilePersistence($this->directory))
            ->addTool($tools);
    }

    /**
     * @return Message[]
     */
    protected function history(): array
    {
        return (new ChatHistory(new FileMessageStore($this->directory), 'thread'))->getMessages();
    }

    protected function resultMessage(): ToolResultMessage
    {
        $result = $this->history()[2] ?? null;
        $this->assertInstanceOf(ToolResultMessage::class, $result);

        return $result;
    }

    protected function assertCanceled(ToolCall $call): void
    {
        $result = $call->getResult();

        $this->assertMatchesRegularExpression('/cancel/i', $result instanceof ToolOutput ? $result->getText() : (string) $result);
    }

    /**
     * The second task's request carries the canceled exchange as the history
     * holds it, and ends with the new question.
     */
    protected function assertNextTaskStarts(ToolInterface ...$tools): void
    {
        $answer = $this->agent(...$tools)->chat(new UserMessage('Second task'))->getMessage();

        $this->assertSame('Second answer', $answer->getContent());
        $sent = $this->provider->getRecorded()[1]->messages;
        $this->assertInstanceOf(ToolCallMessage::class, $sent[1]);
        $this->assertEquals($this->history()[2], $sent[2]);
        $last = end($sent);
        $this->assertInstanceOf(UserMessage::class, $last);
        $this->assertSame('Second task', $last->getContent());
    }

    public function test_a_turn_waiting_for_an_approval_is_canceled_from_another_process(): void
    {
        $this->provider = new FakeAIProvider(
            new ToolCallMessage(null, [ToolCall::make('lookup', 'call_1', ['query' => 'PHP'])]),
            new AssistantMessage('Second answer'),
        );
        $tool = (new CountingTool())->requireApproval();
        $this->assertTrue($this->agent($tool)->chat(new UserMessage('First task'))->isInterrupted());

        $this->agent($tool)->cancelToolCalls()->run();

        $this->assertNull($this->agent()->inspect());
        $this->provider->assertCallCount(1);
        $this->assertSame(0, CountingTool::$executions);
        $this->assertCanceled($this->resultMessage()->getToolCalls()[0]);

        $this->assertNextTaskStarts($tool);
        $this->assertSame(0, CountingTool::$executions);
    }

    public function test_a_turn_waiting_for_an_external_result_is_canceled_and_keeps_the_local_result(): void
    {
        $this->provider = new FakeAIProvider(
            new ToolCallMessage(null, [
                new ToolCall('browser', 'external', ['selector' => '#title'], deferred: true),
                new ToolCall('lookup', 'local', ['query' => 'PHP']),
            ]),
            new AssistantMessage('Second answer'),
        );
        $tools = [new FrontendTool('browser'), new CountingTool()];
        $this->assertTrue($this->agent(...$tools)->chat(new UserMessage('First task'))->isInterrupted());
        $this->assertSame(1, CountingTool::$executions);

        $this->agent(...$tools)->cancelToolCalls()->run();

        $this->assertNull($this->agent()->inspect());
        $this->provider->assertCallCount(1);
        [$external, $local] = $this->resultMessage()->getToolCalls();
        $this->assertCanceled($external);
        $this->assertSame('Results for: PHP', $local->getResult());

        $this->assertNextTaskStarts(...$tools);
        $this->assertSame(1, CountingTool::$executions);
    }

    public function test_a_call_approved_before_the_cancel_never_runs(): void
    {
        $this->provider = new FakeAIProvider(new ToolCallMessage(null, [
            ToolCall::make('lookup', 'call_1', ['query' => 'PHP']),
            ToolCall::make('lookup', 'call_2', ['query' => 'Laravel']),
        ]));
        $tool = (new CountingTool())->requireApproval();
        $this->agent($tool)->chat(new UserMessage('First task'));
        $this->assertTrue($this->agent($tool)->submitApprovalDecisions(['call_1' => 'approve'])->run()->isInterrupted());

        $this->agent($tool)->cancelToolCalls()->run();

        $this->assertSame(0, CountingTool::$executions);
        $this->provider->assertCallCount(1);
        [$approved, $pending] = $this->resultMessage()->getToolCalls();
        $this->assertCanceled($approved);
        $this->assertCanceled($pending);
    }

    public function test_a_result_delivered_before_the_cancel_is_kept(): void
    {
        $this->provider = new FakeAIProvider(new ToolCallMessage(null, [
            new ToolCall('browser', 'a', deferred: true),
            new ToolCall('browser', 'b', deferred: true),
        ]));
        $tool = new FrontendTool('browser');
        $this->agent($tool)->chat(new UserMessage('First task'));
        $this->assertTrue($this->agent($tool)->submitToolResults(['a' => ['result' => 'Title']])->run()->isInterrupted());

        $this->agent($tool)->cancelToolCalls()->run();

        [$delivered, $canceled] = $this->resultMessage()->getToolCalls();
        $this->assertSame('Title', $delivered->getResult());
        $this->assertCanceled($canceled);
        $this->provider->assertCallCount(1);
    }

    public function test_a_result_delivered_with_a_cancel_is_kept(): void
    {
        $this->provider = new FakeAIProvider(new ToolCallMessage(null, [
            new ToolCall('browser', 'a', deferred: true),
            new ToolCall('browser', 'b', deferred: true),
        ]));
        $tool = new FrontendTool('browser');
        $this->agent($tool)->chat(new UserMessage('First task'));

        $this->agent($tool)->submitToolResults(['a' => ['result' => 'Title'], 'b' => 'cancel'])->run();

        [$delivered, $canceled] = $this->resultMessage()->getToolCalls();
        $this->assertSame('Title', $delivered->getResult());
        $this->assertCanceled($canceled);
        $this->assertNull($this->agent()->inspect());
        $this->provider->assertCallCount(1);
    }

    public function test_an_approval_prepared_before_the_cancel_ran_is_refused(): void
    {
        $this->provider = new FakeAIProvider(new ToolCallMessage(null, [ToolCall::make('lookup', 'call_1', ['query' => 'PHP'])]));
        $tool = (new CountingTool())->requireApproval();
        $this->agent($tool)->chat(new UserMessage('First task'));
        $approval = $this->agent($tool)->submitApprovalDecisions(['call_1' => 'approve']);

        $this->agent($tool)->cancelToolCalls()->run();

        try {
            $approval->run();
            $this->fail('An approval of a canceled turn must not run.');
        } catch (StaleWorkflowRunException) {
        }
        $this->assertSame(0, CountingTool::$executions);
        $this->provider->assertCallCount(1);
    }

    public function test_nothing_to_cancel_is_refused(): void
    {
        $this->provider = new FakeAIProvider();

        $this->expectException(InputTranslationException::class);
        $this->expectExceptionMessage('there is nothing to cancel');

        $this->agent()->cancelToolCalls();
    }
}
