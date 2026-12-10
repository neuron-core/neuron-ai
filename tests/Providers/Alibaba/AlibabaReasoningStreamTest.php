<?php

declare(strict_types=1);

namespace NeuronAI\Tests\Providers\Alibaba;

use NeuronAI\Chat\Messages\Stream\Chunks\StreamChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Providers\Alibaba\DashScopeOpenAI;
use NeuronAI\Tests\Support\ReasoningStreamAssertions;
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
     * DashScope sends both reasoning_content and content in every delta: the
     * empty one carries an empty string. Both must be streamed — reasoning as
     * ReasoningChunk, the formal answer as TextChunk — and accumulated into
     * the final message without one shadowing the other.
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

        $text = array_values(array_filter($chunks, fn (StreamChunk $chunk): bool => $chunk instanceof TextChunk && $chunk->content !== ''));
        $this->assertSame(['Answer'], array_map(fn (TextChunk $chunk): string => $chunk->content, $text));

        $this->assertSame('Answer', $message->getContent());
        $this->assertSame(implode('', $fragments), $message->getReasoning()?->content);
        $this->assertCount(2, $message->getContentBlocks());
        foreach ($chunks as $chunk) {
            $this->assertSame($message->getId(), $chunk->messageId);
        }
    }

    public function test_absent_reasoning_delegates_to_parent_text(): void
    {
        $events = [
            ['choices' => [['index' => 0, 'delta' => ['reasoning_content' => null, 'content' => 'Answer']]]],
            ['choices' => [['index' => 0, 'delta' => ['content' => '!'], 'finish_reason' => 'stop']]],
        ];
        $provider = new DashScopeOpenAI('test', 'model', httpClient: $this->streamClient($this->sse($events)));
        [$chunks, $message] = $this->consumeReasoningStream($provider->stream(new UserMessage('Question')), []);
        $this->assertCount(2, $chunks);
        $this->assertSame('Answer!', $message->getContent());
        $this->assertNull($message->getReasoning());
    }
}
