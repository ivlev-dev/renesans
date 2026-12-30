<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__, 4) . '/vendor/autoload.php';

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Benchmarks\Result;
use Renesans\EventLoop\Loop;
use Renesans\Http\Cache\ResponseCacheMiddleware;
use Renesans\Http\Cache\ResponseCacheOptions;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use Renesans\Http\PushRequest;
use Renesans\Http\Router;
use Renesans\Server\ServerOptions;
use Renesans\Server\TlsOptions;
use function Renesans\Coroutine\sleep;

$options = Result::parseOptions($argv);
$port = Result::intOption($options, 'port', 9101);
$mode = Result::stringOption($options, 'mode', 'basic');
$work = Result::intOption($options, 'work', 200);
$tlsCert = Result::stringOption($options, 'tls-cert', '');
$tlsKey = Result::stringOption($options, 'tls-key', '');

if (!in_array($mode, ['basic', 'framework', 'push', 'payload', 'cache'], true)) {
    fwrite(STDERR, "Unknown --mode={$mode}, expected basic, framework, push, payload or cache\n");
    exit(2);
}

if ($work < 1) {
    fwrite(STDERR, "Option --work must be at least 1\n");
    exit(2);
}

$json = json_encode(['status' => 'ok', 'service' => 'renesans'], JSON_UNESCAPED_SLASHES);
if (!is_string($json)) {
    fwrite(STDERR, "failed to encode benchmark payload\n");
    exit(2);
}

$serverOptions = null;
if ($tlsCert !== '') {
    if (!is_file($tlsCert)) {
        fwrite(STDERR, "TLS certificate not found: {$tlsCert}\n");
        exit(2);
    }
    $serverOptions = new ServerOptions(tls: new TlsOptions(
        localCert: $tlsCert,
        localKey: $tlsKey !== '' ? $tlsKey : null,
        alpnProtocols: ['h2', 'http/1.1'],
    ));
}

$http = new HttpServer('127.0.0.1:' . $port, $serverOptions);

if ($mode === 'basic') {
    $http->setHandler(
        static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['Content-Type' => 'text/plain'],
            'OK',
        ),
    );
} elseif ($mode === 'framework') {
    $router = new Router();
    $router->get(
        '/',
        static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['Content-Type' => 'application/json'],
            $json,
        ),
    );
    $router->post(
        '/echo',
        static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['Content-Type' => 'application/json'],
            $json,
        ),
    );
    $http->use(
        static fn (ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface => $handler
            ->handle($request)
            ->withHeader('X-Middleware', '1'),
    );
    $http->setHandler($router);
} elseif ($mode === 'push') {
    $activeStreams = 0;

    $http->setPushHandler(
        static function (ServerRequestInterface $request): iterable {
            if ($request->getUri()->getPath() !== '/index') {
                return [];
            }

            return [new PushRequest('/asset', 'GET', ['Accept' => 'text/plain'])];
        },
    );
    $http->setHandler(
        static function (ServerRequestInterface $request) use (&$activeStreams): ResponseInterface {
            $path = $request->getUri()->getPath();

            if ($path === '/index') {
                return new Response(200, ['Content-Type' => 'text/plain'], 'index');
            }

            if ($path === '/asset') {
                return new Response(200, ['Content-Type' => 'text/plain'], 'asset');
            }

            if ($path === '/multiplex') {
                $activeStreams++;
                $startedWith = $activeStreams;
                sleep(0.005);
                $activeStreams--;

                return new Response(
                    200,
                    ['Content-Type' => 'text/plain', 'X-Streams-At-Start' => (string) $startedWith],
                    'ok',
                );
            }

            return new Response(200, ['Content-Type' => 'text/plain'], 'OK');
        },
    );
} elseif ($mode === 'payload') {
    $items = [];

    for ($i = 0; $i < 500; $i++) {
        $items[] = [
            'id' => $i,
            'name' => 'renesans-compression-payload',
            'value' => str_repeat('abcdef0123456789', 4) . '-' . $i,
        ];
    }

    $payload = json_encode(['items' => $items], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    if (!is_string($payload)) {
        fwrite(STDERR, "failed to encode compression payload\n");
        exit(2);
    }

    $http->setHandler(
        static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['Content-Type' => 'application/json'],
            $payload,
        ),
    );
} else {
    $http->use(new ResponseCacheMiddleware(new ResponseCacheOptions(
        defaultTtl: 60,
        maxEntries: 100000,
        maxBodyBytes: 1048576,
        requireExplicitCacheability: false,
    )));
    $http->setHandler(
        static function (ServerRequestInterface $request) use ($work): ResponseInterface {
            $seed = $request->getUri()->getPath() . '?' . $request->getUri()->getQuery();
            $digest = $seed;

            for ($i = 0; $i < $work; $i++) {
                $digest = hash('sha256', $digest . $i);
            }

            $body = json_encode(
                ['work' => $work, 'query' => $request->getUri()->getQuery(), 'digest' => $digest],
                JSON_UNESCAPED_SLASHES,
            );

            if (!is_string($body)) {
                return new Response(500, ['Content-Type' => 'text/plain'], 'encode failed');
            }

            return new Response(200, ['Content-Type' => 'application/json'], $body);
        },
    );
}

try {
    $http->start();
} catch (Throwable $error) {
    fwrite(STDERR, 'Failed to listen on 127.0.0.1:' . $port . ': ' . $error->getMessage() . "\n");
    exit(1);
}

echo "READY\n";
fflush(STDOUT);

Loop::run();
