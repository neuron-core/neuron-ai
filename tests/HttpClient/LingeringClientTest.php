<?php

declare(strict_types=1);

namespace NeuronAI\Tests\HttpClient;

use NeuronAI\HttpClient\Curl\CurlHttpClient;
use NeuronAI\HttpClient\HttpRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function http_build_query;
use function proc_terminate;

use const PHP_BINARY;

/**
 * A PHP-FPM worker outlives the requests it serves, and so do the connections a request
 * leaves open: they add up until the worker runs out of file descriptors.
 */
class LingeringClientTest extends TestCase
{
    use BootsFixtureServer {
        setUpBeforeClass as protected bootKeepAliveServer;
        tearDownAfterClass as protected stopKeepAliveServer;
    }

    protected static string $appUri;

    /**
     * @var resource
     */
    protected static $appProcess;

    public static function setUpBeforeClass(): void
    {
        static::bootKeepAliveServer();

        $port = static::freePort();
        static::$appUri = "http://127.0.0.1:{$port}";
        // One process serves every request, like a PHP-FPM worker.
        static::$appProcess = static::startServer(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/fixtures/lingering_client_app.php'],
            $port,
            ['KEEP_ALIVE_SERVER' => static::$baseUri],
        );
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(static::$appProcess);
        static::stopKeepAliveServer();
    }

    protected static function serverCommand(int $port): array
    {
        return [PHP_BINARY, __DIR__ . '/fixtures/keep_alive_server.php', (string) $port];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function uses(): iterable
    {
        yield 'request' => ['request'];
        yield 'finished stream' => ['finished stream'];
        yield 'abandoned stream' => ['abandoned stream'];
    }

    #[DataProvider('uses')]
    public function test_the_end_of_a_php_request_closes_its_connections(string $use): void
    {
        $openBefore = $this->openConnections();

        for ($visit = 0; $visit < 3; $visit++) {
            $this->visitApp($use);
        }
        // Served once the previous PHP request has ended completely.
        $this->visitApp('nothing');

        $this->assertSame($openBefore, $this->openConnections());
    }

    public function test_requests_and_streams_reuse_one_connection(): void
    {
        $client = new CurlHttpClient();
        $request = HttpRequest::get(static::$baseUri);

        $first = $client->request($request)->json()['connection'];
        $second = $client->request($request)->json()['connection'];
        $stream = $client->stream($request);
        $third = $stream->readLine();
        $stream->close();

        $this->assertSame($first, $second);
        $this->assertStringContainsString($first, $third);
        $this->assertSame($first, $client->request($request)->json()['connection']);
    }

    protected function visitApp(string $use): void
    {
        $response = (new CurlHttpClient())->request(
            HttpRequest::get(static::$appUri . '/?' . http_build_query(['use' => $use]))
        );

        $this->assertSame('done', $response->body);
    }

    /**
     * Counts the connection that asks as well.
     */
    protected function openConnections(): int
    {
        return (new CurlHttpClient())->request(HttpRequest::get(static::$baseUri))->json()['open'];
    }
}
