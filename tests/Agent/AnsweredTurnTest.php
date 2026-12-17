<?php

declare(strict_types=1);

namespace NeuronAI\Tests\Agent;

use Closure;
use NeuronAI\Agent\Agent;
use NeuronAI\Chat\History\InMemoryMessageStore;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Tests\StructuredOutput\Stub\Headline;
use NeuronAI\Workflow\Persistence\InMemoryPersistence;
use NeuronAI\Workflow\WorkflowState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_unique;
use function iterator_to_array;
use function serialize;
use function unserialize;

/**
 * A queue may deliver a job again after its turn completed. On an answered
 * thread every message starts a new turn, the same message too: telling a
 * repeated delivery apart is the application's job. A run that brings no
 * message has no turn to start.
 */
class AnsweredTurnTest extends TestCase
{
    protected InMemoryPersistence $persistence;

    protected InMemoryMessageStore $messages;

    protected FakeAIProvider $provider;

    protected function setUp(): void
    {
        $this->persistence = new InMemoryPersistence();
        $this->messages = new InMemoryMessageStore();
        $this->provider = new FakeAIProvider(
            new AssistantMessage('PHP is a language.'),
            new AssistantMessage('PHP is a scripting language.'),
        );
    }

    /**
     * A fresh instance per delivery, as separate workers would build it.
     */
    protected function agent(): Agent
    {
        return Agent::make(workflowId: 'thread')
            ->setPersistence($this->persistence)
            ->setMessageStore($this->messages)
            ->setAiProvider($this->provider);
    }

    /**
     * @return array<string, array{Closure(Agent, UserMessage): WorkflowState}>
     */
    public static function deliveries(): array
    {
        return [
            'chat()' => [
                static fn (Agent $agent, UserMessage $question): WorkflowState => $agent->chat($question),
            ],
            'stream()' => [
                static function (Agent $agent, UserMessage $question): WorkflowState {
                    $stream = $agent->stream($question);
                    iterator_to_array($stream, false);

                    return $stream->getReturn();
                },
            ],
        ];
    }

    #[DataProvider('deliveries')]
    public function test_a_message_delivered_again_on_an_answered_thread_starts_a_new_turn(Closure $deliver): void
    {
        $job = serialize(new UserMessage('What is PHP?'));
        $deliver($this->agent(), unserialize($job));

        $state = $deliver($this->agent(), unserialize($job));

        $this->assertSame('PHP is a scripting language.', $state->getMessage()?->getContent());
        $this->assertSame(
            ['What is PHP?', 'PHP is a language.', 'What is PHP?', 'PHP is a scripting language.'],
            array_map(static fn (Message $message): ?string => $message->getContent(), $this->messages->loadActive('thread')),
        );
    }

    public function test_a_message_object_sent_twice_is_stored_as_a_copy_and_keeps_its_id(): void
    {
        $question = new UserMessage('What is PHP?');
        $id = $question->getId();

        $this->agent()->chat($question);
        $this->agent()->chat($question);

        $ids = array_map(static fn (Message $message): string => $message->getId(), $this->messages->loadActive('thread'));
        $this->assertCount(4, array_unique($ids));
        $this->assertSame($id, $question->getId());
    }

    public function test_a_structured_question_delivered_again_gets_a_new_output(): void
    {
        $this->provider = new FakeAIProvider(
            new AssistantMessage('{"title": "PHP 9 released"}'),
            new AssistantMessage('{"title": "PHP 9 is out"}'),
        );
        $job = serialize(new UserMessage('Write a headline about PHP 9'));
        $this->agent()->structured(unserialize($job), Headline::class);

        $headline = $this->agent()->structured(unserialize($job), Headline::class);

        $this->assertInstanceOf(Headline::class, $headline);
        $this->assertSame('PHP 9 is out', $headline->title);
        $this->assertSame(2, $this->provider->getCallCount());
    }

    /**
     * @return array<string, array{Closure(Agent): WorkflowState}>
     */
    public static function runsWithoutMessage(): array
    {
        return [
            'run()' => [
                static fn (Agent $agent): WorkflowState => $agent->run(),
            ],
            'chat()' => [
                static fn (Agent $agent): WorkflowState => $agent->chat(),
            ],
            'stream()' => [
                static function (Agent $agent): WorkflowState {
                    $stream = $agent->stream();
                    iterator_to_array($stream, false);

                    return $stream->getReturn();
                },
            ],
        ];
    }

    #[DataProvider('runsWithoutMessage')]
    public function test_a_run_with_no_message_on_an_answered_thread_ends_with_its_last_answer(Closure $run): void
    {
        $this->agent()->chat(new UserMessage('What is PHP?'));

        $state = $run($this->agent());

        $this->assertSame('PHP is a language.', $state->getMessage()?->getContent());
        $this->assertSame(1, $this->provider->getCallCount());
        $this->assertCount(2, $this->messages->loadActive('thread'));
        $this->assertNull($this->agent()->inspect());
    }
}
