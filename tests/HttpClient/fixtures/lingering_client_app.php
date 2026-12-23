<?php

declare(strict_types=1);

/*
 * A web application whose HTTP client survives until the end of the PHP request, as one held
 * by a service container does. `use` names what the application does with the client before.
 */

use NeuronAI\HttpClient\Curl\CurlHttpClient;
use NeuronAI\HttpClient\HttpRequest;

require \dirname(__DIR__, 3) . '/vendor/autoload.php';

$client = new CurlHttpClient();
$request = HttpRequest::get((string) \getenv('KEEP_ALIVE_SERVER'));

$used = match ($_GET['use']) {
    'request' => $client->request($request),
    'finished stream', 'abandoned stream' => $client->stream($request),
    default => null,
};

if ($_GET['use'] === 'finished stream') {
    while (!$used->eof()) {
        $used->read(8192);
    }
}

// Only the end of the request releases a reference cycle.
$container = new stdClass();
$container->services = [$client, $used];
$container->self = $container;

echo 'done';
