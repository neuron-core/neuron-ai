<?php

declare(strict_types=1);

namespace NeuronAI\Tests\A2A;

use ArrayObject;
use NeuronAI\A2A\AgentMessageHandler;
use NeuronAI\Agent\Adapters\AgentChunkAdapter;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\AgentState;
use NeuronAI\Chat\Enums\SourceType;
use NeuronAI\Chat\History\InMemoryMessageStore;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ContentBlocks\AudioContent;
use NeuronAI\Chat\Messages\ContentBlocks\FileContent;
use NeuronAI\Chat\Messages\ContentBlocks\ImageContent;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Chat\Messages\ContentBlocks\VideoContent;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Tests\A2A\Stub\DeleteFileTool;
use NeuronAI\Tests\A2A\Stub\InterleavingAgent;
use NeuronAI\Tests\A2A\Stub\TestClient;
use NeuronAI\Tests\A2A\Stub\WaitingAgent;
use NeuronAI\Tests\A2A\Stub\WeatherTool;
use NeuronAI\Tools\FrontendTool;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Workflow\Persistence\InMemoryPersistence;
use NeuronCore\A2A\Repository\InMemoryTaskRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function base64_encode;
use function implode;
use function iterator_to_array;
use function json_encode;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

class AgentMessageHandlerTest extends TestCase
{
    protected InMemoryTaskRepository $tasks;

    protected InMemoryPersistence $persistence;

    protected InMemoryMessageStore $messages;

    /**
     * @var ArrayObject<int, string>
     */
    protected ArrayObject $deleted;

    protected function setUp(): void
    {
        $this->tasks = new InMemoryTaskRepository();
        $this->persistence = new InMemoryPersistence();
        $this->messages = new InMemoryMessageStore();
        $this->deleted = new ArrayObject();
        InterleavingAgent::afterInspect(null);
    }

    public function test_the_answer_streams_as_one_artifact_and_completes_the_task(): void
    {
        $client = $this->client(new FakeAIProvider(new AssistantMessage('Rome is sunny today.')));

        $items = iterator_to_array($client->stream('Weather in Rome?'), false);

        $chunks = array_values(array_filter(array_column(array_column($items, 'result'), 'artifactUpdate')));
        $this->assertSame(['Rome ', 'is su', 'nny t', 'oday.', ''], array_map(fn (array $chunk): string => $chunk['artifact']['parts'][0]['text'], $chunks));
        $this->assertCount(1, array_unique(array_column(array_column($chunks, 'artifact'), 'artifactId')));
        $this->assertSame([false, true, true, true, true], array_map(fn (array $chunk): bool => $chunk['append'] ?? false, $chunks));
        $this->assertSame([false, false, false, false, true], array_map(fn (array $chunk): bool => $chunk['lastChunk'] ?? false, $chunks));

        $task = $client->task($chunks[0]['taskId']);
        $this->assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
        $this->assertArrayNotHasKey('message', $task['status']);
        $this->assertSame([['text' => 'Rome is sunny today.']], $task['artifacts'][0]['parts']);
    }

    public function test_the_text_of_two_model_messages_is_kept_apart(): void
    {
        $client = $this->client(new FakeAIProvider(
            new ToolCallMessage('Let me check.', [new ToolCall('get_weather', 'call_1', ['city' => 'Rome'])]),
            new AssistantMessage('It is sunny.'),
        ));

        $task = $this->taskOf($client->send('Weather in Rome?'));

        $this->assertSame("Let me check.\n\nIt is sunny.", $this->answerOf($task));
    }

    public function test_an_answer_without_text_completes_the_task(): void
    {
        $task = $this->taskOf($this->client(new FakeAIProvider(new AssistantMessage('')))->send('Say nothing.'));

        $this->assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
        $this->assertArrayNotHasKey('artifacts', $task);
    }

    public function test_the_tasks_of_one_conversation_share_the_agent_memory(): void
    {
        $provider = new FakeAIProvider(new AssistantMessage('Hello Ada.'), new AssistantMessage('You are Ada.'));
        $client = $this->client($provider);

        $first = $this->taskOf($client->send('I am Ada.'));
        $client->send('Who am I?', $first['contextId']);

        $this->assertSame(['I am Ada.', 'Hello Ada.', 'Who am I?'], $this->texts($provider->getRecorded()[1]->messages));
    }

    public function test_two_callers_never_share_a_conversation(): void
    {
        $provider = new FakeAIProvider(new AssistantMessage('Hello Ada.'), new AssistantMessage('Hello Bob.'));

        $this->client($provider, 'alice')->send('I am Ada.', 'shared-context');
        $this->client($provider, 'bob')->send('I am Bob.', 'shared-context');

        $this->assertSame(['I am Bob.'], $this->texts($provider->getRecorded()[1]->messages));
    }

    public function test_a_tool_that_needs_approval_makes_the_task_wait_for_the_client(): void
    {
        $client = $this->client(new FakeAIProvider($this->deleteCall('call_1', '/tmp/report.txt')));

        $task = $this->taskOf($client->send('Delete the report.'));

        $this->assertSame('TASK_STATE_INPUT_REQUIRED', $task['status']['state']);
        [$question, $data] = $task['status']['message']['parts'];
        $this->assertStringContainsString('delete_file {"path":"/tmp/report.txt"} (It deletes data.)', $question['text']);
        $this->assertStringContainsString('Reply "approve" to go ahead.', $question['text']);
        $this->assertSame(['approval' => ['actions' => [[
            'id' => 'call_1',
            'name' => 'delete_file',
            'inputs' => ['path' => '/tmp/report.txt'],
            'reason' => 'It deletes data.',
        ]]]], $data['data']);
        $this->assertSame([], $this->deleted->getArrayCopy());
    }

    #[DataProvider('approvals')]
    public function test_an_approval_runs_the_tool_and_completes_the_task(string|array $answer): void
    {
        $client = $this->client(new FakeAIProvider($this->deleteCall('call_1', '/tmp/report.txt'), new AssistantMessage('Done.')));
        $waiting = $this->taskOf($client->send('Delete the report.'));

        $task = $this->taskOf($client->send($answer, $waiting['contextId'], $waiting['id']));

        $this->assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
        $this->assertSame(['/tmp/report.txt'], $this->deleted->getArrayCopy());
        $this->assertSame('Done.', $this->answerOf($task));
    }

    /**
     * @return array<string, array{string|list<array<string, mixed>>}>
     */
    public static function approvals(): array
    {
        return [
            'approve' => ['approve'],
            'yes' => ['Yes!'],
            'ok' => ['OK.'],
            'spaces and punctuation' => ['  Approved!  '],
            'quoted' => ['"approve"'],
            'punctuation of another script' => ['yes！'],
            'data part' => [[['data' => ['decisions' => ['call_1' => ['decision' => 'approve']]]]]],
        ];
    }

    #[DataProvider('refusals')]
    public function test_any_other_answer_rejects_the_tool_and_the_agent_reads_it(string $answer): void
    {
        $provider = new FakeAIProvider($this->deleteCall('call_1', '/tmp/report.txt'), new AssistantMessage('I kept it.'));
        $client = $this->client($provider);
        $waiting = $this->taskOf($client->send('Delete the report.'));

        $task = $this->taskOf($client->send($answer, $waiting['contextId'], $waiting['id']));

        $this->assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
        $this->assertSame([], $this->deleted->getArrayCopy());
        $this->assertStringContainsString($answer, $this->sentToModel($provider, 1));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusals(): array
    {
        return [
            'yes with more words' => ['yes please, but keep a copy'],
            'no' => ['no'],
            'a refusal in another script' => ['ok, не удаляй'],
            'an emoji' => ['OK 🚫'],
            'even a friendly emoji' => ['ok 👍'],
        ];
    }

    public function test_a_rejection_in_a_data_part_passes_its_reason_to_the_agent(): void
    {
        $provider = new FakeAIProvider($this->deleteCall('call_1', '/tmp/report.txt'), new AssistantMessage('I kept it.'));
        $client = $this->client($provider);
        $waiting = $this->taskOf($client->send('Delete the report.'));

        $decisions = ['call_1' => ['decision' => 'reject', 'reason' => 'It is still needed.']];
        $client->send([['data' => ['decisions' => $decisions]]], $waiting['contextId'], $waiting['id']);

        $this->assertSame([], $this->deleted->getArrayCopy());
        $this->assertStringContainsString('It is still needed.', $this->sentToModel($provider, 1));
    }

    /**
     * @param list<array<string, mixed>> $answer
     */
    #[DataProvider('invalidAnswers')]
    public function test_an_invalid_answer_is_refused_and_the_task_keeps_waiting(array $answer): void
    {
        $client = $this->client(new FakeAIProvider($this->deleteCall('call_1', '/tmp/report.txt'), new AssistantMessage('Done.')));
        $waiting = $this->taskOf($client->send('Delete the report.'));

        $refused = $client->send($answer, $waiting['contextId'], $waiting['id']);

        $this->assertSame(-32602, $refused['error']['code']);
        $this->assertSame('TASK_STATE_INPUT_REQUIRED', $client->task($waiting['id'])['status']['state']);
        $this->assertSame('TASK_STATE_COMPLETED', $this->taskOf($client->send('approve', $waiting['contextId'], $waiting['id']))['status']['state']);
    }

    /**
     * @return array<string, array{list<array<string, mixed>>}>
     */
    public static function invalidAnswers(): array
    {
        return [
            'decision not an object' => [[['data' => ['decisions' => ['call_1' => 'approve']]]]],
            'unknown decision' => [[['data' => ['decisions' => ['call_1' => ['decision' => 'maybe']]]]]],
            'approve with a reason' => [[['data' => ['decisions' => ['call_1' => ['decision' => 'approve', 'reason' => 'Fine.']]]]]],
            'reason not a text' => [[['data' => ['decisions' => ['call_1' => ['decision' => 'reject', 'reason' => 42]]]]]],
            'unknown tool call' => [[['data' => ['decisions' => ['call_9' => ['decision' => 'approve']]]]]],
            'no decisions' => [[['data' => ['decisions' => []]]]],
            'no text' => [[['data' => ['note' => 'approve']]]],
        ];
    }

    public function test_a_new_message_takes_over_a_conversation_waiting_for_approval(): void
    {
        $provider = new FakeAIProvider($this->deleteCall('call_1', '/tmp/report.txt'), new AssistantMessage('Sunny.'));
        $client = $this->client($provider);
        $waiting = $this->taskOf($client->send('Delete the report.'));

        $task = $this->taskOf($client->send('Weather in Rome?', $waiting['contextId']));

        $this->assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
        $this->assertSame('Sunny.', $this->answerOf($task));
        $provider->assertCallCount(2);
        $this->assertStringContainsString('The call was canceled before it ran.', $this->sentToModel($provider, 1));
        $this->assertSame([], $this->deleted->getArrayCopy());

        $late = $this->taskOf($client->send('approve', $waiting['contextId'], $waiting['id']));

        $this->assertSame('TASK_STATE_CANCELED', $late['status']['state']);
        $this->assertSame([], $this->deleted->getArrayCopy());
    }

    public function test_an_answer_never_approves_the_tools_of_another_task(): void
    {
        $client = $this->client(new FakeAIProvider(
            $this->deleteCall('call_1', '/tmp/report.txt'),
            $this->deleteCall('call_2', '/etc/important'),
            new AssistantMessage('Done.'),
        ));
        $first = $this->taskOf($client->send('Delete the report.'));
        $second = $this->taskOf($client->send('Delete the important file.', $first['contextId']));

        $late = $this->taskOf($client->send('approve', $first['contextId'], $first['id']));

        $this->assertSame('TASK_STATE_CANCELED', $late['status']['state']);
        $this->assertSame([], $this->deleted->getArrayCopy());
        $this->assertSame('TASK_STATE_INPUT_REQUIRED', $client->task($second['id'])['status']['state']);

        $this->taskOf($client->send('approve', $second['contextId'], $second['id']));

        $this->assertSame(['/etc/important'], $this->deleted->getArrayCopy());
    }

    public function test_an_answer_is_refused_when_a_new_message_took_the_conversation_over_meanwhile(): void
    {
        $alice = $this->client(new FakeAIProvider($this->deleteCall('call_1', '/tmp/report.txt')), agent: InterleavingAgent::class);
        $newcomer = $this->client(new FakeAIProvider($this->deleteCall('call_1', '/etc/important')), agent: InterleavingAgent::class);
        $waiting = $this->taskOf($alice->send('Delete the report.', 'shared-context'));
        InterleavingAgent::afterInspect(fn (): array => $newcomer->send('Delete the important file.', 'shared-context'));

        $refused = $alice->send('approve', 'shared-context', $waiting['id']);

        $this->assertSame(-32004, $refused['error']['code']);
        $this->assertSame([], $this->deleted->getArrayCopy());
    }

    public function test_an_answer_is_refused_when_its_question_was_partly_answered_meanwhile(): void
    {
        $client = $this->client(new FakeAIProvider(
            new ToolCallMessage(null, [new ToolCall('delete_file', 'call_1', ['path' => '/tmp/a']), new ToolCall('delete_file', 'call_2', ['path' => '/tmp/b'])]),
            new AssistantMessage('Deleted /tmp/b.'),
        ), agent: InterleavingAgent::class);
        $waiting = $this->taskOf($client->send('Delete both files.'));
        InterleavingAgent::afterInspect(fn (Agent $thread): AgentState => $thread->submitApprovalDecisions(['call_1' => 'reject'])->run());

        $refused = $client->send('approve', $waiting['contextId'], $waiting['id']);

        $this->assertSame(-32004, $refused['error']['code']);
        $this->assertSame([], $this->deleted->getArrayCopy());

        $task = $this->taskOf($client->send('approve', $waiting['contextId'], $waiting['id']));
        $this->assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
        $this->assertSame(['/tmp/b'], $this->deleted->getArrayCopy());
    }

    #[DataProvider('readsBeforeTheApproval')]
    public function test_a_new_message_is_answered_when_the_approval_it_would_cancel_was_answered_meanwhile(int $reads): void
    {
        $alice = $this->client(new FakeAIProvider($this->deleteCall('call_1', '/tmp/report.txt'), new AssistantMessage('Deleted.')), agent: InterleavingAgent::class);
        $newcomer = $this->client(new FakeAIProvider(new AssistantMessage('Sunny.')), agent: InterleavingAgent::class);
        $waiting = $this->taskOf($alice->send('Delete the report.', 'shared-context'));
        InterleavingAgent::afterInspect(fn (): array => $alice->send('approve', 'shared-context', $waiting['id']), $reads);

        $task = $this->taskOf($newcomer->send('Weather in Rome?', 'shared-context'));

        $this->assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
        $this->assertSame(['/tmp/report.txt'], $this->deleted->getArrayCopy());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function readsBeforeTheApproval(): array
    {
        return ['before the cancel reads the run' => [1], 'after the cancel read the run' => [2]];
    }

    public function test_a_message_to_a_conversation_still_answering_is_refused(): void
    {
        $client = $this->client(new FakeAIProvider(new AssistantMessage('Rome is sunny today.'), new AssistantMessage('Hi.')));
        $stream = $client->stream('Weather in Rome?', 'busy-context');
        $stream->current();

        $refused = $client->send('Hello?', 'busy-context');

        $this->assertSame(-32004, $refused['error']['code']);
        iterator_to_array($stream, false);
        $this->assertSame('TASK_STATE_COMPLETED', $this->taskOf($client->send('Hello?', 'busy-context'))['status']['state']);
    }

    public function test_a_pause_of_the_agent_own_fails_its_task_and_the_next_message_is_answered_with_the_memory_kept(): void
    {
        $provider = new FakeAIProvider(new AssistantMessage('Hi Ada.'), new AssistantMessage('Your name is Ada.'));
        $client = $this->client($provider, agent: WaitingAgent::class);
        $client->send('My name is Ada.', 'context-1');

        $failed = $this->taskOf($client->send('Wait for my consent.', 'context-1'));
        $task = $this->taskOf($client->send('What is my name?', 'context-1'));

        $this->assertSame('TASK_STATE_FAILED', $failed['status']['state']);
        $this->assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
        $this->assertStringContainsString('My name is Ada.', $this->sentToModel($provider, 1));
    }

    public function test_a_provider_failure_before_the_answer_starts_is_an_error_and_the_next_message_works(): void
    {
        $failed = $this->client($this->providerDownAfter())->send('Weather in Rome?', 'context-1');

        $this->assertSame(-32603, $failed['error']['code']);

        $task = $this->taskOf($this->client(new FakeAIProvider(new AssistantMessage('Sunny.')))->send('Weather in Rome?', 'context-1'));
        $this->assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
    }

    public function test_a_provider_failure_after_the_answer_started_fails_the_task_and_the_next_message_works(): void
    {
        $client = $this->client($this->providerDownAfter(new ToolCallMessage('Let me check.', [new ToolCall('get_weather', 'call_1', ['city' => 'Rome'])])));

        $failed = $this->taskOf($client->send('Weather in Rome?', 'context-1'));

        $this->assertSame('TASK_STATE_FAILED', $failed['status']['state']);
        $this->assertSame('Let me check.', $this->answerOf($failed));

        $task = $this->taskOf($this->client(new FakeAIProvider(new AssistantMessage('Sunny.')))->send('Weather in Rome?', 'context-1'));
        $this->assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
    }

    public function test_a_tool_the_client_must_run_fails_the_task_and_the_next_message_works(): void
    {
        $client = $this->client(new FakeAIProvider(
            new ToolCallMessage(null, [new ToolCall('pick_color', 'call_1', deferred: true)]),
            new AssistantMessage('Sunny.'),
        ));

        $failed = $this->taskOf($client->send('Pick a color.'));
        $task = $this->taskOf($client->send('Weather in Rome?', $failed['contextId']));

        $this->assertSame('TASK_STATE_FAILED', $failed['status']['state']);
        $this->assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
    }

    public function test_a_stream_adapter_of_the_app_does_not_hide_the_answer(): void
    {
        $agent = $this->agent(new FakeAIProvider(new AssistantMessage('Sunny.')))->setStreamAdapter(fn (): AgentChunkAdapter => new AgentChunkAdapter());
        $client = new TestClient(new AgentMessageHandler($agent, 'alice'), $this->tasks);

        $this->assertSame('Sunny.', $this->answerOf($this->taskOf($client->send('Weather in Rome?'))));
    }

    public function test_files_reach_the_agent_by_media_type_and_links_only_as_text(): void
    {
        $provider = new FakeAIProvider(new AssistantMessage('Got them.'));
        $client = $this->client($provider);

        $client->send([
            ['text' => 'Read these.'],
            ['raw' => base64_encode('png bytes'), 'mediaType' => 'image/png'],
            ['raw' => base64_encode('wav bytes'), 'mediaType' => 'audio/wav'],
            ['raw' => base64_encode('mp4 bytes'), 'mediaType' => 'video/mp4'],
            ['raw' => base64_encode('pdf bytes'), 'mediaType' => 'application/pdf', 'filename' => 'report.pdf'],
            ['url' => 'file:///etc/passwd', 'mediaType' => 'application/pdf', 'filename' => 'passwd.pdf'],
            ['data' => ['city' => 'Rome']],
        ]);

        [$text, $image, $audio, $video, $file, $link, $data] = $provider->getRecorded()[0]->messages[0]->getContentBlocks();
        $this->assertInstanceOf(TextContent::class, $text);
        $this->assertInstanceOf(ImageContent::class, $image);
        $this->assertSame([base64_encode('png bytes'), SourceType::BASE64, 'image/png'], [$image->content, $image->sourceType, $image->mediaType]);
        $this->assertInstanceOf(AudioContent::class, $audio);
        $this->assertSame([base64_encode('wav bytes'), SourceType::BASE64, 'audio/wav'], [$audio->content, $audio->sourceType, $audio->mediaType]);
        $this->assertInstanceOf(VideoContent::class, $video);
        $this->assertSame([base64_encode('mp4 bytes'), SourceType::BASE64, 'video/mp4'], [$video->content, $video->sourceType, $video->mediaType]);
        $this->assertInstanceOf(FileContent::class, $file);
        $this->assertSame([SourceType::BASE64, 'report.pdf'], [$file->sourceType, $file->filename]);
        $this->assertInstanceOf(TextContent::class, $link);
        $this->assertSame('[file not opened: file:///etc/passwd (passwd.pdf, application/pdf)]', $link->content);
        $this->assertInstanceOf(TextContent::class, $data);
        $this->assertSame('{"city":"Rome"}', $data->content);
    }

    /**
     * @param class-string<Agent> $agent
     */
    protected function client(AIProviderInterface $provider, string $caller = 'alice', string $agent = Agent::class): TestClient
    {
        return new TestClient(new AgentMessageHandler($this->agent($provider, $agent), $caller), $this->tasks);
    }

    /**
     * @param class-string<Agent> $class
     */
    protected function agent(AIProviderInterface $provider, string $class = Agent::class): Agent
    {
        return $class::make()
            ->setAiProvider($provider)
            ->addTool([new WeatherTool(), new DeleteFileTool($this->deleted), new FrontendTool('pick_color', 'Ask the user for a color.')])
            ->setPersistence($this->persistence)
            ->setMessageStore($this->messages);
    }

    /**
     * FakeAIProvider fails like a provider that is down once it has no answers left.
     */
    protected function providerDownAfter(Message ...$answers): FakeAIProvider
    {
        return new FakeAIProvider(...$answers);
    }

    /**
     * Everything the agent sent to the model in its call number $call (from 0), as JSON.
     */
    protected function sentToModel(FakeAIProvider $provider, int $call): string
    {
        return json_encode($provider->getRecorded()[$call]->messages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    protected function deleteCall(string $id, string $path): ToolCallMessage
    {
        return new ToolCallMessage(null, [new ToolCall('delete_file', $id, ['path' => $path])]);
    }

    /**
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    protected function taskOf(array $answer): array
    {
        $this->assertArrayHasKey('result', $answer, json_encode($answer, JSON_THROW_ON_ERROR));

        return $answer['result']['task'];
    }

    /**
     * @param array<string, mixed> $task
     */
    protected function answerOf(array $task): string
    {
        return implode('', array_column($task['artifacts'][0]['parts'] ?? [], 'text'));
    }

    /**
     * @param Message[] $messages
     * @return list<string>
     */
    protected function texts(array $messages): array
    {
        return array_map(fn (Message $message): string => (string) $message->getContent(), $messages);
    }
}
