<?php

declare(strict_types=1);

namespace NeuronAI\Tests\Providers\Deepseek;

use GuzzleHttp\Psr7\Response;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Providers\Deepseek\DeepseekMessages;
use NeuronAI\Tests\Support\RecordsHttpRequests;
use NeuronAI\Tests\Tools\Stub\ToolStub;
use NeuronAI\Tools\ToolCall;
use PHPUnit\Framework\TestCase;

use function json_decode;

use const JSON_THROW_ON_ERROR;

class DeepseekMessagesTest extends TestCase
{
    use RecordsHttpRequests;

    protected const ANSWER = '{"role":"assistant","stop_reason":"end_turn","content":[{"type":"text","text":"ok"}],"usage":{"input_tokens":3,"output_tokens":1}}';

    protected function provider(): DeepseekMessages
    {
        return new DeepseekMessages(
            'sk-test',
            'deepseek-flash',
            httpClient: $this->recordingClient(new Response(200, body: self::ANSWER)),
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function sentBody(int $index = 0): array
    {
        return json_decode((string) $this->sentRequests[$index]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed> the declared tool by name
     */
    protected function declaredTool(string $name): array
    {
        foreach ($this->sentBody()['tools'] as $tool) {
            if (($tool['name'] ?? null) === $name) {
                return $tool;
            }
        }

        $this->fail('Tool not declared: '.$name);
    }

    public function test_chat_targets_the_anthropic_compatible_messages_endpoint(): void
    {
        $this->provider()->chat(new UserMessage('Hi'));

        $this->assertSame(['POST https://api.deepseek.com/anthropic/v1/messages'], $this->sentTargets());
    }

    public function test_deferred_tools_are_declared_with_defer_loading_and_resident_ones_are_not(): void
    {
        $provider = $this->provider();
        $provider->setTools([
            new ToolStub('tool_search', 'Search for available tools by name or description.'),
            new ToolStub('get_weather', 'Get the current weather for a city'),
        ]);
        $provider->withDeferredTools(['get_weather']);

        $provider->chat(new UserMessage('Hi'));

        $this->assertTrue($this->declaredTool('get_weather')['defer_loading']);
        $this->assertArrayNotHasKey('defer_loading', $this->declaredTool('tool_search'));
    }

    public function test_a_request_never_defers_every_declared_tool(): void
    {
        $provider = $this->provider();
        $provider->setTools([
            new ToolStub('get_weather', 'Get the current weather for a city'),
            new ToolStub('get_time', 'Get the current time'),
        ]);
        $provider->withDeferredTools(['get_weather', 'get_time']);

        $provider->chat(new UserMessage('Hi'));

        $this->assertTrue($this->declaredTool('get_weather')['defer_loading']);
        $this->assertArrayNotHasKey('defer_loading', $this->declaredTool('get_time'));
    }

    public function test_a_tool_search_result_loads_its_matches_as_tool_reference_blocks(): void
    {
        $provider = $this->provider();
        $provider->setTools([
            new ToolStub('tool_search', 'Search for available tools by name or description.'),
            new ToolStub('get_weather', 'Get the current weather for a city'),
            new ToolStub('get_time', 'Get the current time'),
        ]);
        $provider->withDeferredTools(['get_weather', 'get_time']);

        $call = new ToolCall('tool_search', 'call_1', ['query' => 'weather']);
        $provider->chat(
            new UserMessage('What is the weather in Paris?'),
            new ToolCallMessage(null, [$call]),
            new ToolResultMessage([(clone $call)->setResult("Found 1 tool(s):\n- get_weather: Get the current weather for a city")]),
        );

        $result = $this->sentBody()['messages'][2]['content'][0];

        $this->assertSame('tool_result', $result['type']);
        $this->assertSame('call_1', $result['tool_use_id']);
        $this->assertSame([['type' => 'tool_reference', 'tool_name' => 'get_weather']], $result['content']);
    }

    public function test_tool_results_of_other_tools_keep_their_text(): void
    {
        $provider = $this->provider();
        $provider->setTools([
            new ToolStub('tool_search', 'Search for available tools by name or description.'),
            new ToolStub('get_weather', 'Get the current weather for a city'),
        ]);
        $provider->withDeferredTools(['get_weather']);

        $provider->chat(
            new UserMessage('What is the weather in Paris?'),
            new ToolCallMessage(null, [new ToolCall('get_weather', 'call_2', ['city' => 'Paris'])]),
            new ToolResultMessage([(new ToolCall('get_weather', 'call_2', ['city' => 'Paris']))->setResult('Sunny')]),
        );

        $result = $this->sentBody()['messages'][2]['content'][0];

        $this->assertSame('Sunny', $result['content']);
    }
}
