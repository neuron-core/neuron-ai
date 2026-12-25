<?php

declare(strict_types=1);

namespace NeuronAI\Tests\HttpClient;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use NeuronAI\Exceptions\HttpException;
use NeuronAI\HttpClient\Amp\AmpHttpClient;
use NeuronAI\HttpClient\HttpMethod;
use NeuronAI\HttpClient\HttpRequest;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;

use function Amp\async;
use function fclose;
use function fopen;
use function fwrite;
use function is_resource;
use function rewind;
use function trim;

class AmpHttpClientTest extends TestCase
{
    use BootsFixtureServer;

    public function test_an_already_cancelled_request_throws_with_the_original_cause(): void
    {
        $source = new DeferredCancellation();
        $source->cancel();
        $client = new AmpHttpClient(cancellation: $source->getCancellation());

        try {
            $client->request(HttpRequest::get(static::$baseUri . '/json'));
            $this->fail('Expected the request to be cancelled');
        } catch (HttpException $exception) {
            $this->assertInstanceOf(CancelledException::class, $exception->getPrevious());
        }
    }

    public function test_cancelling_a_stream_before_headers_leaves_another_request_running(): void
    {
        $source = new DeferredCancellation();
        $client = new AmpHttpClient(cancellation: $source->getCancellation());
        $other = async(static fn () => (new AmpHttpClient())->request(HttpRequest::get(static::$baseUri . '/delay')));
        EventLoop::delay(0.05, static fn () => $source->cancel());

        try {
            $client->stream(HttpRequest::get(static::$baseUri . '/slow'));
            $this->fail('Expected cancellation before the server sent headers');
        } catch (HttpException $exception) {
            $this->assertInstanceOf(CancelledException::class, $exception->getPrevious());
        }

        $this->assertSame('done', $other->await()->body);
    }

    public function test_cancellation_interrupts_buffering_a_response_body(): void
    {
        $source = new DeferredCancellation();
        $client = new AmpHttpClient(cancellation: $source->getCancellation());
        EventLoop::delay(0.05, static fn () => $source->cancel());

        try {
            $client->request(HttpRequest::get(static::$baseUri . '/sse'));
            $this->fail('Expected cancellation while buffering the response');
        } catch (HttpException $exception) {
            $this->assertInstanceOf(CancelledException::class, $exception->getPrevious());
        }
    }

    public function test_cancellation_reaches_multipart_requests_before_headers(): void
    {
        $source = new DeferredCancellation();
        $client = new AmpHttpClient(cancellation: $source->getCancellation());
        $file = fopen('php://temp', 'w+');
        fwrite($file, 'audio bytes');
        rewind($file);
        EventLoop::delay(0.05, static fn () => $source->cancel());

        try {
            $client->stream(HttpRequest::post(static::$baseUri . '/slow', ['file' => $file]));
            $this->fail('Expected the upload to be cancelled');
        } catch (HttpException $exception) {
            $this->assertInstanceOf(CancelledException::class, $exception->getPrevious(), $exception->getMessage());
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }

    public function test_array_body_is_sent_as_json(): void
    {
        $echo = (new AmpHttpClient())->request(HttpRequest::post(static::$baseUri . '/echo', ['key' => 'value', 'n' => 1]))->json();

        $this->assertSame('POST', $echo['method']);
        $this->assertSame('application/json', $echo['contentType']);
        $this->assertSame('{"key":"value","n":1}', $echo['body']);
    }

    public function test_a_body_that_cannot_be_json_encoded_fails_naming_the_cause(): void
    {
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Malformed UTF-8 characters');

        (new AmpHttpClient())->request(HttpRequest::post(static::$baseUri . '/echo', ['text' => "invalid \xB1 utf-8"]));
    }

    public function test_raw_string_body_and_its_content_type_are_sent_unchanged(): void
    {
        $echo = (new AmpHttpClient())->request(
            new HttpRequest(HttpMethod::PUT, static::$baseUri . '/echo', ['Content-Type' => 'text/plain'], "raw\nbody")
        )->json();

        $this->assertSame('PUT', $echo['method']);
        $this->assertSame('text/plain', $echo['contentType']);
        $this->assertSame("raw\nbody", $echo['body']);
    }

    public function test_multipart_part_is_uploaded_with_its_filename(): void
    {
        $file = fopen('php://temp', 'w+');
        fwrite($file, 'audio bytes');
        rewind($file);

        try {
            $result = (new AmpHttpClient())->request(new HttpRequest(
                method: HttpMethod::POST,
                uri: static::$baseUri . '/multipart',
                body: ['file' => ['contents' => $file, 'filename' => 'audio.mp3'], 'model' => 'whisper-1'],
            ))->json();
        } finally {
            fclose($file);
        }

        $this->assertSame(['model' => 'whisper-1'], $result['fields']);
        $this->assertSame('audio.mp3', $result['files']['file']['name']);
        $this->assertSame('audio bytes', $result['files']['file']['content']);
    }

    public function test_relative_requests_resolve_against_the_base_uri(): void
    {
        $client = new AmpHttpClient();
        $this->assertSame($client, $client->withBaseUri(static::$baseUri . '/'));

        $this->assertSame(['status' => 'success'], $client->request(HttpRequest::get('/json'))->json());
    }

    public function test_with_headers_merges_defaults_case_insensitively(): void
    {
        $client = new AmpHttpClient(customHeaders: ['authorization' => 'Bearer old', 'X-Hook' => 'kept']);
        $this->assertSame($client, $client->withHeaders(['Authorization' => 'Bearer new']));

        $echo = $client->request(HttpRequest::get(static::$baseUri . '/echo'))->json();

        $this->assertSame('Bearer new', $echo['authorization']);
        $this->assertSame('kept', $echo['xHook']);
    }

    public function test_with_timeout_applies_to_later_requests(): void
    {
        $client = new AmpHttpClient();
        $this->assertSame($client, $client->withTimeout(0.01));

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/^Network error during GET .*\/delay: /');

        $client->request(HttpRequest::get(static::$baseUri . '/delay'));
    }

    public function test_a_response_cut_short_throws_a_network_error(): void
    {
        try {
            (new AmpHttpClient())->request(HttpRequest::get(static::$baseUri . '/truncated'));
            $this->fail('A truncated response must not be returned as complete');
        } catch (HttpException $exception) {
            $this->assertNull($exception->response);
            $this->assertStringStartsWith('Network error during GET ' . static::$baseUri . '/truncated: ', $exception->getMessage());
            $this->assertNotNull($exception->getPrevious());
        }
    }

    public function test_error_status_throws_http_exception_with_response(): void
    {
        try {
            (new AmpHttpClient())->request(HttpRequest::get(static::$baseUri . '/error'));
            $this->fail('Expected HttpException was not thrown');
        } catch (HttpException $exception) {
            $this->assertNotNull($exception->response);
            $this->assertSame(422, $exception->response->statusCode);
            $this->assertSame(['error' => 'invalid input'], $exception->response->json());
            $this->assertSame(
                'HTTP 422 error during GET ' . static::$baseUri . '/error: {"error":"invalid input"}',
                $exception->getMessage(),
            );
            $this->assertSame(static::$baseUri . '/error', $exception->request?->uri);
        }
    }

    public function test_stream_error_status_throws_http_exception_with_body(): void
    {
        try {
            (new AmpHttpClient())->stream(HttpRequest::get(static::$baseUri . '/error'));
            $this->fail('Expected HttpException was not thrown');
        } catch (HttpException $exception) {
            $this->assertNotNull($exception->response);
            $this->assertSame(422, $exception->response->statusCode);
            $this->assertSame(['error' => 'invalid input'], $exception->response->json());
        }
    }

    public function test_stream_delivers_the_body_line_by_line(): void
    {
        $stream = (new AmpHttpClient())->stream(HttpRequest::get(static::$baseUri . '/sse'));

        $lines = [];
        while (!$stream->eof()) {
            $line = trim($stream->readLine());
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        $stream->close();

        $this->assertSame(['data: chunk0', 'data: chunk1', 'data: chunk2'], $lines);
    }

    public function test_cancellation_interrupts_a_pending_read_between_events(): void
    {
        $source = new DeferredCancellation();
        $client = new AmpHttpClient(cancellation: $source->getCancellation());
        $stream = $client->stream(HttpRequest::get(static::$baseUri . '/sse'));

        try {
            $this->assertSame("data: chunk0\n", $stream->readLine());
            $this->assertSame("\n", $stream->readLine());
            EventLoop::defer(static fn () => $source->cancel());
            $stream->readLine();
            $this->fail('Expected cancellation before the next event');
        } catch (HttpException $exception) {
            $this->assertInstanceOf(CancelledException::class, $exception->getPrevious());
        } finally {
            $stream->close();
        }
    }

    public function test_sends_neuron_user_agent_by_default(): void
    {
        $response = (new AmpHttpClient())->request(HttpRequest::get(static::$baseUri . '/echo'));

        $this->assertEquals('neuron-ai/4.x', $response->json()['userAgent']);
    }

    public function test_custom_user_agent_replaces_the_default(): void
    {
        $client = (new AmpHttpClient())->withHeaders(['User-Agent' => 'my-app/1.0']);

        $response = $client->request(HttpRequest::get(static::$baseUri . '/echo'));

        $this->assertEquals('my-app/1.0', $response->json()['userAgent']);
    }
}
