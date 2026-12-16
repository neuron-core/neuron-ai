<?php

declare(strict_types=1);

namespace NeuronAI\Tests\A2A\Stub;

use Generator;
use NeuronCore\A2A\Contract\MessageHandlerInterface;
use NeuronCore\A2A\Contract\TaskRepositoryInterface;
use NeuronCore\A2A\JsonRpc\JsonRpcError;
use NeuronCore\A2A\JsonRpc\JsonRpcRequest;
use NeuronCore\A2A\JsonRpc\JsonRpcResponse;
use NeuronCore\A2A\Model\AgentCard\AgentCapabilities;
use NeuronCore\A2A\Model\AgentCard\AgentCard;
use NeuronCore\A2A\Model\AgentCard\AgentInterface;
use NeuronCore\A2A\Server\A2AServer;
use Psr\Log\NullLogger;

use function array_filter;
use function bin2hex;
use function is_string;
use function random_bytes;

/**
 * Sends A2A requests to a server in this process, as a remote client would, and returns their JSON form.
 */
class TestClient
{
    protected A2AServer $server;

    public function __construct(MessageHandlerInterface $handler, TaskRepositoryInterface $tasks)
    {
        $card = new AgentCard(
            name: 'Files',
            description: 'Manages files.',
            supportedInterfaces: [new AgentInterface('https://agent.example.com/a2a')],
            version: '1.0.0',
            capabilities: new AgentCapabilities(streaming: true),
            defaultInputModes: ['text/plain', 'application/json', 'image/png', 'audio/wav', 'video/mp4', 'application/pdf'],
            defaultOutputModes: ['text/plain', 'application/json'],
            skills: [],
        );

        $this->server = new A2AServer($card, $tasks, $handler, new NullLogger());
    }

    /**
     * @param string|list<array<string, mixed>> $parts A text, or the parts of the message.
     * @return array<string, mixed> The JSON-RPC answer, with its result or its error.
     */
    public function send(string|array $parts, ?string $contextId = null, ?string $taskId = null): array
    {
        return $this->answer($this->server->handleRequest($this->request('SendMessage', $parts, $contextId, $taskId)));
    }

    /**
     * @param string|list<array<string, mixed>> $parts
     * @return Generator<int, array<string, mixed>> The JSON-RPC answer of each streamed item, read as the client reads it.
     */
    public function stream(string|array $parts, ?string $contextId = null): Generator
    {
        $answer = $this->server->handleRequest($this->request('SendStreamingMessage', $parts, $contextId, null));

        foreach ($answer instanceof Generator ? $answer : [$answer] as $item) {
            yield $this->answer($item);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function task(string $taskId): array
    {
        return $this->answer($this->server->handleRequest(new JsonRpcRequest('2.0', 'GetTask', ['id' => $taskId], 1)))['result'];
    }

    /**
     * @param string|list<array<string, mixed>> $parts
     */
    protected function request(string $method, string|array $parts, ?string $contextId, ?string $taskId): JsonRpcRequest
    {
        $message = array_filter([
            'messageId' => bin2hex(random_bytes(8)),
            'role' => 'ROLE_USER',
            'parts' => is_string($parts) ? [['text' => $parts]] : $parts,
            'contextId' => $contextId,
            'taskId' => $taskId,
        ]);

        return new JsonRpcRequest('2.0', $method, ['message' => $message], 1);
    }

    /**
     * @return array<string, mixed>
     */
    protected function answer(JsonRpcResponse|JsonRpcError|Generator|null $answer): array
    {
        return $answer instanceof JsonRpcResponse || $answer instanceof JsonRpcError ? $answer->toArray() : [];
    }
}
