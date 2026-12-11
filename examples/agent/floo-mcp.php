<?php

declare(strict_types=1);

use NeuronAI\Agent\Agent;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\MCP\McpConnector;
use NeuronAI\Providers\Anthropic\Anthropic;

require_once __DIR__ . '/../../vendor/autoload.php';

$apiKey = \getenv('ANTHROPIC_API_KEY');
if (!\is_string($apiKey) || $apiKey === '') {
    throw new \RuntimeException('Set ANTHROPIC_API_KEY before running this example.');
}

$flooKey = \getenv('FLOO_KEY');
if (!\is_string($flooKey) || $flooKey === '') {
    throw new \RuntimeException('Set FLOO_KEY before running this example. Get a key from https://getfloo.com/docs/guides/mcp');
}

/*
 * Floo is a remote MCP server: it builds and runs production web apps with
 * your agent (hosting, Postgres, auth, scheduled jobs and storage, managed
 * through MCP). Passing a `url` selects the Streamable HTTP transport, and
 * `token` is sent as an `Authorization: Bearer <token>` header on every
 * request. No local server process is started.
 *
 * Docs: https://getfloo.com/docs/guides/mcp
 */
$result = Agent::make()
    ->setThreadId('demo')
    ->setAiProvider(
        new Anthropic(
            $apiKey,
            'claude-sonnet-5'
        )
    )
    ->setInstructions('You are a helpful assistant. Use the Floo tools to build and run production web apps.')
    ->addTool(
        McpConnector::make([
            'url' => 'https://api.getfloo.com/mcp',
            'token' => $flooKey,
        ])->tools()
    )
    ->chat(
        new UserMessage('List my Floo organizations and apps, then create an app and deploy it.')
    )
    ->getMessage();

\var_dump($result);
