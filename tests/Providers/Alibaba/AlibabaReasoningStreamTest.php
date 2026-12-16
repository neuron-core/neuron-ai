<?php

declare(strict_types=1);

namespace NeuronAI\Tests\Providers\Alibaba;

use NeuronAI\Chat\Messages\ContentBlocks\ReasoningContent;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Chat\Messages\Stream\Chunks\ReasoningChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\StreamChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolArgumentChunk;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Providers\Alibaba\DashScopeOpenAI;
use NeuronAI\Tests\Support\ReasoningStreamAssertions;
use NeuronAI\Tests\Tools\Stub\ToolStub;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_map;
use function array_values;
use function implode;

class AlibabaReasoningStreamTest extends TestCase
{
    use ReasoningStreamAssertions;

    /**
     * DashScope sends both reasoning_content and content in every delta, with the
     * inactive field as an empty string. Both channels must be streamed correctly
     * and accumulate into the final message without shadowing one another.
     *
     * @param string[] $fragments
     * @param string[] $expected
     */
    #[DataProvider('reasoning_sequences')]
    public function test_reasoning_and_content_are_both_streamed(array $fragments, array $expected): void
    {
        $events = [];
        foreach ($fragments as $fragment) {
            $events[] = ['id' => 'msg-test', 'choices' => [['index' => 0, 'delta' => ['reasoning_content' => $fragment, 'content' => '']]]];
        }
        $events[] = ['id' => 'msg-test', 'choices' => [['index' => 0, 'delta' => ['reasoning_content' => '', 'content' => 'Answer'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 4]];
        $provider = new DashScopeOpenAI('test', 'model', httpClient: $this->streamClient($this->sse($events)));
        [$chunks, $message] = $this->consumeReasoningStream($provider->stream(new UserMessage('Question')), $expected);

        // No empty TextChunks anywhere — reasoning deltas carry content: "" which we skip
        $emptyText = array_values(array_filter($chunks, fn (StreamChunk $chunk): bool => $chunk instanceof TextChunk && $chunk->content === ''));
        $this->assertSame([], $emptyText);

        // Exactly one non-empty TextChunk for the final answer
        $textChunks = array_values(array_filter($chunks, fn (StreamChunk $chunk): bool => $chunk instanceof TextChunk));
        $this->assertSame(['Answer'], array_map(fn (TextChunk $chunk): string => $chunk->content, $textChunks));

        $this->assertSame('Answer', $message->getContent());

        // Empty reasoning fragments are skipped; a fully-empty sequence leaves
        // no reasoning block on the final message. `?:` would treat '0' as empty,
        // so we compare against '' explicitly.
        $nonEmptyReasoning = implode('', array_filter($fragments, fn (string $f): bool => $f !== ''));
        $expectedReasoning = $nonEmptyReasoning !== '' ? $nonEmptyReasoning : null;
        $this->assertSame($expectedReasoning, $message->getReasoning()?->content);

        // When there is reasoning, we also have the text block — otherwise just text.
        $this->assertCount($expectedReasoning !== null ? 2 : 1, $message->getContentBlocks());

        foreach ($chunks as $chunk) {
            $this->assertSame($message->getId(), $chunk->messageId);
        }
    }

    /**
     * The reasoning block (index -1) must come before the text block (index 0)
     * in the accumulated blocks array so the final AssistantMessage renders
     * thinking ahead of the answer.
     */
    public function test_reasoning_block_precedes_text_block(): void
    {
        $events = [
            ['id' => 'msg-test', 'choices' => [['index' => 0, 'delta' => ['reasoning_content' => 'think', 'content' => '']]]],
            ['id' => 'msg-test', 'choices' => [['index' => 0, 'delta' => ['reasoning_content' => '', 'content' => 'Answer'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 4]],
        ];
        $provider = new DashScopeOpenAI('test', 'model', httpClient: $this->streamClient($this->sse($events)));
        [, $message] = $this->consumeReasoningStream($provider->stream(new UserMessage('Question')), ['think']);

        $blocks = $message->getContentBlocks();
        $this->assertInstanceOf(ReasoningContent::class, $blocks[0]);
        $this->assertInstanceOf(TextContent::class, $blocks[1]);
    }

    /**
     * A tool-call turn never has a reasoning block attached, even when the
     * deltas carry reasoning_content: "" alongside the tool_calls array.
     * Tool-call argument chunks still stream normally.
     */
    public function test_tool_call_turn_has_no_reasoning_block(): void
    {
        $events = [
            [
                'id' => 'msg-test',
                'choices' => [[
                    'index' => 0,
                    'delta' => [
                        'reasoning_content' => '',
                        'tool_calls' => [['index' => 0, 'id' => 'call-test', 'type' => 'function', 'function' => ['name' => 'lookup', 'arguments' => '{"query":']]],
                    ],
                    'finish_reason' => null,
                ]],
            ],
            [
                'id' => 'msg-test',
                'choices' => [[
                    'index' => 0,
                    'delta' => [
                        'reasoning_content' => '',
                        'tool_calls' => [['index' => 0, 'function' => ['arguments' => '"test"}']]],
                    ],
                    'finish_reason' => 'tool_calls',
                ]],
                'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 4],
            ],
        ];
        $provider = new DashScopeOpenAI('test', 'model', httpClient: $this->streamClient($this->sse($events)));
        $provider->setTools([new ToolStub('lookup')]);
        [$chunks, $message] = $this->consumeReasoningStream($provider->stream(new UserMessage('Question')), []);

        // No reasoning chunk was yielded at all
        $reasoningChunks = array_values(array_filter($chunks, fn (StreamChunk $chunk): bool => $chunk instanceof ReasoningChunk));
        $this->assertSame([], $reasoningChunks);

        // Tool-call arguments streamed correctly
        $argChunks = array_values(array_filter($chunks, fn (StreamChunk $chunk): bool => $chunk instanceof ToolArgumentChunk));
        $this->assertSame(['{"query":', '"test"}'], array_map(fn (ToolArgumentChunk $chunk): string => $chunk->delta, $argChunks));

        // No reasoning block or metadata leaks into the final message
        $this->assertInstanceOf(ToolCallMessage::class, $message);
        $this->assertNull($message->getReasoning());
        $this->assertNull($message->getMetadata('reasoning_content'));
    }

    /**
     * A thinking turn that ends in a tool call keeps its reasoning and stores no
     * empty text block: the reasoning deltas carry content: "", and an empty text
     * block would go back to DashScope on the next request.
     */
    public function test_thinking_tool_call_turn_keeps_only_reasoning(): void
    {
        $events = [
            ['id' => 'msg-test', 'choices' => [['index' => 0, 'delta' => ['reasoning_content' => 'Need the tool', 'content' => '']]]],
            [
                'id' => 'msg-test',
                'choices' => [[
                    'index' => 0,
                    'delta' => [
                        'reasoning_content' => '',
                        'tool_calls' => [['index' => 0, 'id' => 'call-test', 'type' => 'function', 'function' => ['name' => 'lookup', 'arguments' => '{"query":"test"}']]],
                    ],
                    'finish_reason' => 'tool_calls',
                ]],
                'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 4],
            ],
        ];
        $provider = new DashScopeOpenAI('test', 'model', httpClient: $this->streamClient($this->sse($events)));
        $provider->setTools([new ToolStub('lookup')]);
        [, $message] = $this->consumeReasoningStream($provider->stream(new UserMessage('Question')), ['Need the tool']);

        $this->assertInstanceOf(ToolCallMessage::class, $message);
        $this->assertCount(1, $message->getContentBlocks());
        $this->assertSame('Need the tool', $message->getReasoning()?->content);
    }

    /**
     * A plain answer without any thinking — reasoning_content absent or null —
     * yields TextChunks normally and builds a text-only final message.
     */
    public function test_plain_answer_without_reasoning(): void
    {
        $events = [
            ['choices' => [['index' => 0, 'delta' => ['reasoning_content' => null, 'content' => 'Hi']]]],
            ['choices' => [['index' => 0, 'delta' => ['content' => '!'], 'finish_reason' => 'stop']]],
        ];
        $provider = new DashScopeOpenAI('test', 'model', httpClient: $this->streamClient($this->sse($events)));
        [$chunks, $message] = $this->consumeReasoningStream($provider->stream(new UserMessage('Question')), []);

        $this->assertCount(2, $chunks);
        $this->assertSame('Hi!', $message->getContent());
        $this->assertNull($message->getReasoning());
        $this->assertCount(1, $message->getContentBlocks());
        $this->assertNull($message->getMetadata('reasoning_content'));
    }
}
