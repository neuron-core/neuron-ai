<?php

declare(strict_types=1);

namespace NeuronAI\Tests\Providers\OpenAI\Responses;

use ErrorException;
use Generator;
use GuzzleHttp\Psr7\Response;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\Stream\Chunks\StreamChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolArgumentChunk;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\ProviderException;
use NeuronAI\Providers\OpenAI\Responses\OpenAIResponses;
use NeuronAI\Providers\ProviderResponse;
use NeuronAI\Tests\Providers\Stub\CountingStream;
use NeuronAI\Tests\Providers\Stub\StreamingHttpClient;
use NeuronAI\Tests\Support\ConsumesProviderStreams;
use NeuronAI\Tests\Support\RecordsHttpRequests;
use NeuronAI\Tests\Tools\Stub\ToolStub;
use NeuronAI\Chat\Messages\Stream\Chunks\ImageChunk;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_map;
use function array_values;
use function json_decode;
use function restore_error_handler;
use function set_error_handler;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

class OpenAIResponsesStreamTest extends TestCase
{
    use ConsumesProviderStreams;
    use RecordsHttpRequests;

    protected function provider(string $body): OpenAIResponses
    {
        $provider = new OpenAIResponses('sk-test', 'gpt-test', httpClient: $this->recordingClient(new Response(200, body: $body)));
        $provider->setTools([new ToolStub('weather'), new ToolStub('clock')]);

        return $provider;
    }

    /**
     * @return array<string, mixed>
     */
    protected static function functionCallAdded(string $itemId, string $callId, string $name): array
    {
        return ['type' => 'response.output_item.added', 'item' => ['type' => 'function_call', 'id' => $itemId, 'call_id' => $callId, 'name' => $name, 'arguments' => '']];
    }

    public function test_stream_request_sets_the_stream_flag(): void
    {
        $body = self::sseBody([['type' => 'response.completed', 'response' => ['output' => []]]]);

        $this->consumeStream($this->provider($body)->stream(new UserMessage('Hi')));

        $sent = json_decode((string) $this->sentRequests[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['POST https://api.openai.com/v1/responses'], $this->sentTargets());
        $this->assertTrue($sent['stream']);
    }

    public function test_parallel_function_calls_are_keyed_by_item_id(): void
    {
        $body = self::sseBody([
            ['type' => 'response.output_item.added', 'item' => ['type' => 'message', 'id' => 'msg_1', 'content' => []]],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'delta' => 'Checking.'],
            self::functionCallAdded('fc_a', 'call_a', 'weather'),
            self::functionCallAdded('fc_b', 'call_b', 'clock'),
            ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_b', 'delta' => '{"tz":"UTC"}'],
            ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_a', 'delta' => '{"city":'],
            ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_a', 'delta' => '"Rome"}'],
            ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_unknown', 'delta' => '{"x":1}'],
            ['type' => 'response.function_call_arguments.done', 'item_id' => 'fc_b', 'arguments' => '{"tz":"UTC"}'],
            ['type' => 'response.function_call_arguments.done', 'item_id' => 'fc_a', 'arguments' => '{"city":"Rome"}'],
            ['type' => 'response.completed', 'response' => ['usage' => ['input_tokens' => 7, 'output_tokens' => 3, 'input_tokens_details' => ['cached_tokens' => 2], 'output_tokens_details' => ['reasoning_tokens' => 1]]]],
        ]);

        [$chunks, $message] = $this->consumeStream($this->provider($body)->stream(new UserMessage('Hi')));

        $this->assertInstanceOf(ToolCallMessage::class, $message);
        $this->assertSame('Checking.', $message->getContent());
        $calls = $message->getToolCalls();
        $this->assertSame(['call_a', 'call_b'], [$calls[0]->getCallId(), $calls[1]->getCallId()]);
        $this->assertSame(['city' => 'Rome'], $calls[0]->getInputs());
        $this->assertSame(['tz' => 'UTC'], $calls[1]->getInputs());
        $this->assertSame(
            [['call_b', '{"tz":"UTC"}'], ['call_a', '{"city":'], ['call_a', '"Rome"}']],
            array_map(
                fn (ToolArgumentChunk $chunk): array => [$chunk->toolCallId, $chunk->delta],
                array_values(array_filter($chunks, fn (StreamChunk $chunk): bool => $chunk instanceof ToolArgumentChunk)),
            ),
        );
        $usage = $message->getUsage();
        $this->assertSame([7, 3, 2, 1], [$usage->inputTokens, $usage->outputTokens, $usage->cachedInputTokens, $usage->reasoningTokens]);
    }

    #[DataProvider('citationStreamCases')]
    public function test_citations_are_kept_when_a_stream_returns_a_function_call(string $status, bool $withTool, bool $withCitations): void
    {
        $annotations = $withCitations ? [
            ['type' => 'url_citation', 'url' => 'https://example.com/weather', 'title' => 'Weather', 'start_index' => 0, 'end_index' => 8],
            ['type' => 'file_citation', 'file_id' => 'file_1', 'filename' => 'forecast.pdf', 'index' => 9],
        ] : [];
        $content = [['type' => 'output_text', 'text' => 'Forecast.', 'annotations' => $annotations]];
        $output = [['type' => 'message', 'id' => 'msg_1', 'content' => $content]];
        $events = [
            ['type' => 'response.output_item.added', 'item' => ['type' => 'message', 'id' => 'msg_1', 'content' => []]],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'delta' => 'Forecast.'],
        ];
        foreach ($annotations as $annotation) {
            $events[] = ['type' => 'response.output_text.annotation.added', 'item_id' => 'msg_1', 'annotation' => $annotation];
        }
        if ($withTool) {
            $events[] = self::functionCallAdded('fc_1', 'call_1', 'weather');
            $events[] = ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_1', 'delta' => '{"city":"Rome"}'];
            $events[] = ['type' => 'response.function_call_arguments.done', 'item_id' => 'fc_1', 'arguments' => '{"city":"Rome"}'];
            $output[] = ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'weather', 'arguments' => '{"city":"Rome"}'];
        }

        $events[] = ['type' => 'response.'.$status, 'response' => [
            'status' => $status,
            'output' => $output,
            'usage' => ['input_tokens' => 7, 'output_tokens' => 3],
        ]];

        [$chunks, $message] = $this->consumeStream($this->provider(self::sseBody($events))->stream(new UserMessage('Weather?')));

        $this->assertSame('Forecast.', $message->getContent());
        $this->assertSame($chunks[0]->messageId, $message->getId());
        $this->assertSame([7, 3], [$message->getUsage()->inputTokens, $message->getUsage()->outputTokens]);
        if ($withTool) {
            $this->assertInstanceOf(ToolCallMessage::class, $message);
            $this->assertSame('call_1', $message->getToolCalls()[0]->getCallId());
            $this->assertSame(['city' => 'Rome'], $message->getToolCalls()[0]->getInputs());
        }
        $citations = $message->getMetadata('citations');
        if (!$withCitations) {
            $this->assertNull($citations);
            return;
        }

        $this->assertIsArray($citations);
        $this->assertCount(2, $citations);
        $this->assertSame('https://example.com/weather', $citations[0]->source);
        $this->assertSame('Weather', $citations[0]->title);
        $this->assertSame([0, 8], [$citations[0]->startIndex, $citations[0]->endIndex]);
        $this->assertSame('file_1', $citations[1]->source);
        $this->assertSame('forecast.pdf', $citations[1]->title);
        $this->assertSame([9, 9], [$citations[1]->startIndex, $citations[1]->endIndex]);
    }

    public static function citationStreamCases(): array
    {
        return [
            'completed with tool' => ['completed', true, true],
            'incomplete with tool' => ['incomplete', true, true],
            'completed without tool' => ['completed', false, true],
            'tool without citations' => ['completed', true, false],
        ];
    }

    public function test_the_final_arguments_of_the_done_event_win_over_the_deltas(): void
    {
        $body = self::sseBody([
            self::functionCallAdded('fc_a', 'call_a', 'weather'),
            ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_a', 'delta' => '{"city":"Ro'],
            ['type' => 'response.function_call_arguments.done', 'item_id' => 'fc_a', 'arguments' => '{"city":"Rome"}'],
            ['type' => 'response.completed', 'response' => []],
        ]);

        [, $message] = $this->consumeStream($this->provider($body)->stream(new UserMessage('Hi')));

        $this->assertInstanceOf(ToolCallMessage::class, $message);
        $this->assertSame(['city' => 'Rome'], $message->getToolCalls()[0]->getInputs());
    }

    /**
     * Frameworks commonly turn PHP warnings into exceptions, so skipped events must not raise any.
     *
     * @param Generator<int, StreamChunk, mixed, ProviderResponse> $stream
     * @return array{0: StreamChunk[], 1: Message}
     */
    protected function consumeWithWarningsAsErrors(Generator $stream): array
    {
        set_error_handler(static function (int $severity, string $message): never {
            throw new ErrorException($message, 0, $severity);
        });

        try {
            return $this->consumeStream($stream);
        } finally {
            restore_error_handler();
        }
    }

    public function test_events_without_a_type_and_non_data_lines_are_skipped(): void
    {
        $body = "event: response.created\n: keep-alive\n"
            .self::sseBody([
                ['sequence_number' => 1],
                ['type' => 'response.in_progress', 'response' => []],
                ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'delta' => 'Hi'],
                ['type' => 'response.completed', 'response' => ['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Hi']]]]]],
            ], "\r\n");

        [$chunks, $message] = $this->consumeWithWarningsAsErrors($this->provider($body)->stream(new UserMessage('Hi')));

        $this->assertCount(1, $chunks);
        $this->assertInstanceOf(AssistantMessage::class, $message);
        $this->assertSame('Hi', $message->getContent());
    }

    public function test_failed_response_event_raises_its_error_message(): void
    {
        $body = self::sseBody([
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'delta' => 'Hi'],
            ['type' => 'response.failed', 'response' => ['error' => ['code' => 'server_error', 'message' => 'Something broke']]],
        ]);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('OpenAI streaming error: Something broke');

        $this->consumeStream($this->provider($body)->stream(new UserMessage('Hi')));
    }

    public function test_malformed_event_payload_aborts_the_stream(): void
    {
        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('Streaming error - Syntax error');

        $this->consumeStream($this->provider("data: {\"type\":\"response.output_text.delta\",\n\n")->stream(new UserMessage('Hi')));
    }

    public function test_a_text_delta_containing_done_is_kept(): void
    {
        $body = self::sseBody([
            ['type' => 'response.output_item.added', 'item' => ['type' => 'message', 'id' => 'msg_1', 'content' => []]],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'delta' => 'Task DONE.'],
            ['type' => 'response.completed', 'response' => ['output' => []]],
        ]);

        [$chunks] = $this->consumeStream($this->provider($body)->stream(new UserMessage('Hi')));

        $this->assertSame(['Task DONE.'], $this->contentsOf(TextChunk::class, $chunks));
    }

    public function test_the_stream_is_read_line_by_line_not_byte_by_byte(): void
    {
        $stream = new CountingStream(self::sseBody([
            ['type' => 'response.output_item.added', 'item' => ['type' => 'message', 'id' => 'msg_1', 'content' => []]],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'delta' => str_repeat('a', 10000)],
            ['type' => 'response.completed', 'response' => ['output' => []]],
        ]));
        $provider = new OpenAIResponses('sk-test', 'gpt-test', httpClient: new StreamingHttpClient($stream));

        [$chunks] = $this->consumeStream($provider->stream(new UserMessage('Hi')));

        $this->assertSame([str_repeat('a', 10000)], $this->contentsOf(TextChunk::class, $chunks));
        $this->assertSame(0, $stream->readCalls);
        $this->assertLessThan(20, $stream->readLineCalls);
    }

    public function test_partial_images_are_streamed_and_the_final_image_is_kept(): void
    {
        $provider = $this->provider(self::sseBody([
            ['type' => 'response.image_generation_call.generating', 'item_id' => 'ig_1'],
            ['type' => 'response.image_generation_call.partial_image', 'item_id' => 'ig_1', 'partial_image_index' => 0, 'partial_image_b64' => 'UEFSVDE='],
            ['type' => 'response.image_generation_call.partial_image', 'item_id' => 'ig_1', 'partial_image_index' => 1, 'partial_image_b64' => 'UEFSVDI='],
            ['type' => 'response.completed', 'response' => ['output' => [['type' => 'image_generation_call', 'id' => 'ig_1', 'status' => 'completed', 'result' => 'RklOQUw=']]]],
        ]));

        [$chunks, $message] = $this->consumeStream($provider->stream(new UserMessage('Draw a fox')));

        // Each partial image is a complete preview of its own
        $this->assertSame(['UEFSVDE=', 'UEFSVDI='], $this->contentsOf(ImageChunk::class, $chunks));
        $this->assertSame('RklOQUw=', $message->getImage()?->content);
        $this->assertCount(1, $message->getContentBlocks());
    }

    public function test_a_tool_call_turn_carries_the_final_image_not_a_concatenation(): void
    {
        $provider = $this->provider(self::sseBody([
            ['type' => 'response.image_generation_call.generating', 'item_id' => 'ig_1'],
            ['type' => 'response.image_generation_call.partial_image', 'item_id' => 'ig_1', 'partial_image_index' => 0, 'partial_image_b64' => 'UEFSVDE='],
            ['type' => 'response.output_item.done', 'item' => ['type' => 'image_generation_call', 'id' => 'ig_1', 'status' => 'completed', 'result' => 'RklOQUw=']],
            self::functionCallAdded('fc_1', 'call_1', 'weather'),
            ['type' => 'response.function_call_arguments.done', 'item_id' => 'fc_1', 'arguments' => '{}'],
            ['type' => 'response.completed', 'response' => ['output' => []]],
        ]));

        [, $message] = $this->consumeStream($provider->stream(new UserMessage('Draw a fox, then check the weather')));

        $this->assertInstanceOf(ToolCallMessage::class, $message);
        $this->assertSame('RklOQUw=', $message->getImage()?->content);
    }

    public function test_a_truncated_stream_reports_its_usage_and_the_incomplete_status(): void
    {
        $provider = $this->provider(self::sseBody([
            ['type' => 'response.output_item.added', 'item' => ['type' => 'message', 'id' => 'msg_1', 'content' => []]],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'delta' => 'Partial'],
            ['type' => 'response.incomplete', 'response' => [
                'status' => 'incomplete',
                'incomplete_details' => ['reason' => 'max_output_tokens'],
                'output' => [['type' => 'message', 'id' => 'msg_1', 'content' => [['type' => 'output_text', 'text' => 'Partial']]]],
                'usage' => ['input_tokens' => 12, 'output_tokens' => 16],
            ]],
        ]));

        [, $message] = $this->consumeStream($provider->stream(new UserMessage('Hi')));

        $this->assertInstanceOf(AssistantMessage::class, $message);
        $this->assertSame('Partial', $message->getContent());
        $this->assertSame([12, 16], [$message->getUsage()?->inputTokens, $message->getUsage()?->outputTokens]);
        $this->assertSame('incomplete', $message->stopReason());
    }

    public function test_a_truncated_stream_keeps_its_complete_tool_calls(): void
    {
        $provider = $this->provider(self::sseBody([
            self::functionCallAdded('fc_1', 'call_1', 'weather'),
            ['type' => 'response.function_call_arguments.done', 'item_id' => 'fc_1', 'arguments' => '{"q":"x"}'],
            ['type' => 'response.incomplete', 'response' => ['status' => 'incomplete', 'output' => [], 'usage' => ['input_tokens' => 5, 'output_tokens' => 7]]],
        ]));

        [, $message] = $this->consumeStream($provider->stream(new UserMessage('Hi')));

        $this->assertInstanceOf(ToolCallMessage::class, $message);
        $this->assertSame('call_1', $message->getToolCalls()[0]->getCallId());
        $this->assertSame(7, $message->getUsage()?->outputTokens);
        $this->assertSame('incomplete', $message->stopReason());
    }

    public function test_a_completed_stream_reports_its_status_as_the_stop_reason(): void
    {
        $provider = $this->provider(self::sseBody([
            ['type' => 'response.output_item.added', 'item' => ['type' => 'message', 'id' => 'msg_1', 'content' => []]],
            ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'delta' => 'Done'],
            ['type' => 'response.completed', 'response' => ['status' => 'completed', 'output' => [['type' => 'message', 'id' => 'msg_1', 'content' => [['type' => 'output_text', 'text' => 'Done']]]]]],
        ]));

        [, $message] = $this->consumeStream($provider->stream(new UserMessage('Hi')));

        $this->assertInstanceOf(AssistantMessage::class, $message);
        $this->assertSame('completed', $message->stopReason());
    }
}
