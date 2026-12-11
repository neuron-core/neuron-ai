<?php

declare(strict_types=1);

namespace NeuronAI\Providers\Alibaba;

use Generator;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ContentBlocks\ReasoningContent;
use NeuronAI\Chat\Messages\Stream\Chunks\ReasoningChunk;
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\Providers\OpenAI\OpenAI;

class DashScopeOpenAI extends OpenAI
{
    public function __construct(
        protected string $key,
        protected string $model,
        protected array $parameters = [],
        protected bool $strict_response = false,
        ?HttpClientInterface $httpClient = null,
        protected string $baseUri = 'https://dashscope.aliyuncs.com/compatible-mode/v1',
    ) {
        parent::__construct($key, $model, $parameters, $strict_response, $httpClient);
    }

    protected function enrichMessage(AssistantMessage $message, ?array $response = null): AssistantMessage
    {
        // First, apply parent enrichMessage
        $message = parent::enrichMessage($message);

        // For chat context: extract reasoning_content from API response
        if (isset($response['choices'][0]['message']['reasoning_content'])) {
            $reasoningContent = $response['choices'][0]['message']['reasoning_content'];
            $message->addContent(new ReasoningContent($reasoningContent));
        }

        return $message;
    }

    /**
     * Process DashScope-specific delta content for tool calls (reasoning_content).
     * Accumulates metadata and yields ReasoningChunk for real-time streaming.
     *
     * @return Generator
     */
    protected function processToolCallDelta(array $choice): Generator
    {
        yield from parent::processToolCallDelta($choice);

        if (isset($choice['delta']['reasoning_content'])) {
            $reasoningContent = $choice['delta']['reasoning_content'];

            $this->streamState->accumulateMetadata('reasoning_content', $reasoningContent);
            $this->streamState->updateContentBlock(
                -1,
                new ReasoningContent($reasoningContent)
            );

            if ($reasoningContent !== '') {
                yield new ReasoningChunk($this->streamState->messageId(), $reasoningContent);
            }
        }
    }

    /**
     * Process DashScope-specific delta content for assistant messages (reasoning_content).
     * Accumulates metadata and yields ReasoningChunk for real-time streaming.
     *
     * @return Generator
     */
    protected function processContentDelta(array $choice): Generator
    {
        // Process the formal answer (content) first — this is the parent behaviour.
        // DashScope always sends both content and reasoning_content in every delta,
        // with one of them being an empty string. We must let the parent run
        // regardless of reasoning_content presence so that TextChunk is yielded.
        yield from parent::processContentDelta($choice);

        if (isset($choice['delta']['reasoning_content'])) {
            $reasoningContent = $choice['delta']['reasoning_content'];

            $this->streamState->accumulateMetadata('reasoning_content', $reasoningContent);
            $this->streamState->updateContentBlock(
                -1,
                new ReasoningContent($reasoningContent)
            );

            if ($reasoningContent !== '') {
                yield new ReasoningChunk($this->streamState->messageId(), $reasoningContent);
            }
        }
    }
}
