<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Coroutine\Future;
use Renesans\Http\Client\Exception\NetworkException;
use Renesans\Http\Client\Exception\TimeoutException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\Stream;
use Renesans\Server\TcpServer;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

final class HttpClientIntegrationTest extends HttpClientTestCase
{
    #[Test]
    public function sendsGetAndPostWithQueryHeadersAndBody(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $payload = [
                'method' => $request->getMethod(),
                'path' => $request->getUri()->getPath(),
                'query' => $request->getUri()->getQuery(),
                'custom' => $request->getHeaderLine('X-Custom'),
                'contentType' => $request->getHeaderLine('Content-Type'),
                'body' => (string) $request->getBody(),
            ];

            return new Response(
                200,
                ['Content-Type' => 'application/json', 'X-Reply' => ['one', 'two']],
                json_encode($payload, JSON_THROW_ON_ERROR),
            );
        });

        $client = $this->createClient();
        $base = $this->serverUrl($server);

        $get = $client->sendRequest(new Request('GET', $base . '/echo?foo=bar&x=1', ['X-Custom' => 'value']));
        self::assertSame(200, $get->getStatusCode());
        self::assertSame('OK', $get->getReasonPhrase());
        self::assertSame('1.1', $get->getProtocolVersion());
        self::assertSame('application/json', $get->getHeaderLine('Content-Type'));
        self::assertSame(['one', 'two'], $get->getHeader('X-Reply'));
        $getPayload = json_decode((string) $get->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('GET', $getPayload['method']);
        self::assertSame('/echo', $getPayload['path']);
        self::assertSame('foo=bar&x=1', $getPayload['query']);
        self::assertSame('value', $getPayload['custom']);
        self::assertSame('', $getPayload['body']);

        $post = $client->sendRequest(new Request(
            'POST',
            $base . '/echo?z=9',
            ['Content-Type' => 'text/plain'],
            new Stream('payload'),
        ));
        $postPayload = json_decode((string) $post->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('POST', $postPayload['method']);
        self::assertSame('payload', $postPayload['body']);
        self::assertSame('text/plain', $postPayload['contentType']);
    }

    #[Test]
    public function appliesDefaultHeadersUserAgentAndAcceptEncoding(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            return new Response(200, [], json_encode([
                'userAgent' => $request->getHeaderLine('User-Agent'),
                'default' => $request->getHeaderLine('X-Default'),
                'acceptEncoding' => $request->getHeaderLine('Accept-Encoding'),
            ], JSON_THROW_ON_ERROR));
        });

        $client = $this->createClient(new HttpClientOptions(
            defaultHeaders: ['X-Default' => 'd'],
            userAgent: 'TestAgent/1.0',
        ));
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/'));
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('TestAgent/1.0', $payload['userAgent']);
        self::assertSame('d', $payload['default']);
        $expectedAcceptEncoding = 'gzip, deflate'
            . (extension_loaded('brotli') ? ', br' : '')
            . (extension_loaded('zstd') ? ', zstd' : '');
        self::assertSame($expectedAcceptEncoding, $payload['acceptEncoding']);
    }

    #[Test]
    public function headResponseHasEmptyBody(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'ignored'));

        $client = $this->createClient();
        $response = $client->sendRequest(new Request('HEAD', $this->serverUrl($server) . '/'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    #[Test]
    public function reusesKeepAliveConnectionAndCloseClosesPool(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $client = $this->createClient();
        $base = $this->serverUrl($server);

        self::assertSame('ok', (string) $client->sendRequest(new Request('GET', $base . '/1'))->getBody());
        self::assertSame('ok', (string) $client->sendRequest(new Request('GET', $base . '/2'))->getBody());
        self::assertSame(1, $server->getConnectionCount());

        $client->close();
        $this->inCoroutine(static function (): void {
            delay(0.02);
        });
        self::assertSame(0, $server->getConnectionCount());

        self::assertSame('ok', (string) $client->sendRequest(new Request('GET', $base . '/3'))->getBody());
        self::assertSame(1, $server->getConnectionCount());
    }

    #[Test]
    public function concurrentRequestsInsideCoroutineRunInParallel(): void
    {
        $server = $this->startHttpServer();
        $log = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$log): ResponseInterface {
            $path = $request->getUri()->getPath();
            $log[] = 'start:' . $path;
            delay(0.03);
            $log[] = 'end:' . $path;

            return new Response(200, [], $path);
        });

        $client = $this->createClient();
        $base = $this->serverUrl($server);

        $result = $this->inCoroutine(static function () use ($client, $base, &$log): array {
            $futures = [];

            foreach (['/a', '/b', '/c'] as $path) {
                $futures[$path] = async(static fn (): ResponseInterface => $client->sendRequest(
                    new Request('GET', $base . $path),
                ));
            }

            /** @var array<string, ResponseInterface> $responses */
            $responses = await(Future::all($futures));

            return [
                'bodies' => [
                    '/a' => (string) $responses['/a']->getBody(),
                    '/b' => (string) $responses['/b']->getBody(),
                    '/c' => (string) $responses['/c']->getBody(),
                ],
                'log' => $log,
            ];
        });

        self::assertSame(['/a' => '/a', '/b' => '/b', '/c' => '/c'], $result['bodies']);
        $firstThree = array_slice($result['log'], 0, 3);

        foreach ($firstThree as $entry) {
            self::assertStringStartsWith('start:', $entry);
        }
    }

    #[Test]
    public function returns404And500AsRegularResponses(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            return match ($request->getUri()->getPath()) {
                '/missing' => new Response(404, ['Content-Type' => 'text/plain'], 'not found'),
                '/error' => new Response(500, ['Content-Type' => 'text/plain'], 'boom'),
                default => new Response(200, [], 'ok'),
            };
        });

        $client = $this->createClient();
        $base = $this->serverUrl($server);

        $missing = $client->sendRequest(new Request('GET', $base . '/missing'));
        self::assertSame(404, $missing->getStatusCode());
        self::assertSame('not found', (string) $missing->getBody());

        $error = $client->sendRequest(new Request('GET', $base . '/error'));
        self::assertSame(500, $error->getStatusCode());
        self::assertSame('boom', (string) $error->getBody());
    }

    #[Test]
    public function requestTimeoutThrowsTimeoutException(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (): ResponseInterface {
            delay(0.3);

            return new Response(200, [], 'late');
        });

        $client = $this->createClient(new HttpClientOptions(
            connectTimeout: 1.0,
            requestTimeout: 0.05,
        ));
        $request = new Request('GET', $this->serverUrl($server) . '/slow');

        try {
            $client->sendRequest($request);
            self::fail('Expected TimeoutException');
        } catch (TimeoutException $error) {
            self::assertInstanceOf(NetworkException::class, $error);
            self::assertSame($request, $error->getRequest());
        }
    }

    #[Test]
    public function connectionRefusedThrowsNetworkException(): void
    {
        $server = $this->startRawServer(static function (): void {
        });
        $port = $server->getPort();
        $server->stop(0.0);

        $client = $this->createClient(new HttpClientOptions(
            connectTimeout: 0.5,
            requestTimeout: 2.0,
        ));
        $request = new Request('GET', 'http://127.0.0.1:' . $port . '/');

        try {
            $client->sendRequest($request);
            self::fail('Expected NetworkException');
        } catch (NetworkException $error) {
            self::assertNotInstanceOf(TimeoutException::class, $error);
            self::assertSame($request, $error->getRequest());
        }
    }

    #[Test]
    public function sendingOutsideCoroutineWhileLoopIsRunningThrowsLogicException(): void
    {
        $client = $this->createClient();
        $caught = null;
        $loop = $this->loop;

        $loop->queue(static function () use ($client, &$caught, $loop): void {
            try {
                $client->sendRequest(new Request('GET', 'http://127.0.0.1:1/'));
            } catch (\LogicException $error) {
                $caught = $error;
            }

            $loop->stop();
        });

        $loop->run();

        self::assertInstanceOf(\LogicException::class, $caught);
    }
}
