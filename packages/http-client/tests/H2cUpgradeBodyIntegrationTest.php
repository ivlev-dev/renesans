<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Future;
use Renesans\Http\Client\Exception\HttpClientException;
use Renesans\Http\Client\Exception\NetworkException;
use Renesans\Http\Client\Exception\RequestException;
use Renesans\Http\Client\Exception\TimeoutException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Tests\Support\Http2TestConnection;
use Renesans\Http\Client\Tests\Support\StreamingTestBody;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\Stream;
use Renesans\Http2\Settings;
use Renesans\Server\Connection;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

final class H2cUpgradeBodyIntegrationTest extends HttpClientTestCase
{
    #[Test]
    public function upgradesPostWithContentLengthStringBody(): void
    {
        $captured = [];
        $server = $this->startRawServer(function (Connection $connection) use (&$captured): void {
            $request = $this->readHttp1Request($connection);

            if ($request === null) {
                return;
            }

            $captured = $request;
            $this->serveH2cUpgrade($connection, 1, static fn (): array => [
                200,
                ['X-Upgrade' => 'post'],
                'upgraded:' . $request['body'],
            ]);
        });

        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 2.0));
        $response = $client->sendRequest(new Request(
            'POST',
            $this->serverUrl($server) . '/submit?x=1',
            ['Content-Type' => 'text/plain', 'X-Custom' => 'v'],
            new Stream('payload-body'),
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('2.0', $response->getProtocolVersion());
        self::assertSame('upgraded:payload-body', (string) $response->getBody());
        self::assertSame('post', $response->getHeaderLine('X-Upgrade'));

        $headers = $captured['headers'];
        self::assertSame('POST', $captured['method']);
        self::assertSame('/submit?x=1', $captured['target']);
        self::assertSame('payload-body', $captured['body']);
        self::assertSame(['12'], $headers['content-length'] ?? null);
        self::assertSame(['h2c'], $headers['upgrade'] ?? null);
        self::assertArrayHasKey('http2-settings', $headers);
        self::assertArrayNotHasKey('transfer-encoding', $headers);
        $connectionTokens = $this->tokens($headers['connection'] ?? []);
        self::assertContains('upgrade', $connectionTokens);
        self::assertContains('http2-settings', $connectionTokens);
    }

    #[Test]
    public function upgradesPostWithChunkedGeneratorBodyAndLargePayload(): void
    {
        $captured = ['body' => '', 'chunked' => false, 'headers' => []];
        $server = $this->startRawServer(function (Connection $connection) use (&$captured): void {
            $request = $this->readHttp1Request($connection);

            if ($request === null) {
                return;
            }

            $captured = [
                'body' => $request['body'],
                'chunked' => strtolower($request['headers']['transfer-encoding'][0] ?? '') === 'chunked',
                'headers' => $request['headers'],
            ];
            $this->serveH2cUpgrade($connection, 1, static fn (): array => [
                200,
                ['X-Length' => (string) strlen($request['body'])],
                'chunked-ok',
            ]);
        });

        $chunks = 40;
        $chunk = str_repeat('a', 5000);
        $body = new StreamingTestBody(static function () use ($chunks, $chunk): \Generator {
            for ($i = 0; $i < $chunks; $i++) {
                yield $chunk;
            }
        });
        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 3.0));
        $response = $client->sendRequest(new Request('POST', $this->serverUrl($server) . '/upload', [], $body));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('2.0', $response->getProtocolVersion());
        self::assertSame('chunked-ok', (string) $response->getBody());
        self::assertSame('200000', $response->getHeaderLine('X-Length'));
        self::assertTrue($captured['chunked']);
        self::assertSame(['h2c'], $captured['headers']['upgrade'] ?? null);
        self::assertArrayHasKey('http2-settings', $captured['headers']);
        self::assertArrayNotHasKey('content-length', $captured['headers']);
        self::assertSame(str_repeat('a', 200_000), $captured['body']);
    }

    #[Test]
    public function upgradesPostWithBodyAgainstRealHttpServer(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $body = (string) $request->getBody();

            return new Response(200, ['X-Server' => 'real'], json_encode([
                'method' => $request->getMethod(),
                'path' => $request->getUri()->getPath(),
                'length' => strlen($body),
                'body' => $body,
            ], JSON_THROW_ON_ERROR));
        });

        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 3.0));
        $response = $client->sendRequest(new Request(
            'POST',
            $this->serverUrl($server) . '/real-post',
            ['Content-Type' => 'text/plain'],
            'real-payload',
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('2.0', $response->getProtocolVersion());
        self::assertSame('real', $response->getHeaderLine('X-Server'));
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('POST', $payload['method']);
        self::assertSame('/real-post', $payload['path']);
        self::assertSame(12, $payload['length']);
        self::assertSame('real-payload', $payload['body']);
    }

    #[Test]
    public function upgradesChunkedLargeBodyAgainstRealHttpServer(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $body = (string) $request->getBody();

            return new Response(200, ['X-Server' => 'real-chunked'], (string) strlen($body) . ':' . hash('sha256', $body));
        });

        $chunks = 40;
        $chunk = str_repeat('b', 5000);
        $body = new StreamingTestBody(static function () use ($chunks, $chunk): \Generator {
            for ($i = 0; $i < $chunks; $i++) {
                yield $chunk;
            }
        });
        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 3.0));
        $response = $client->sendRequest(new Request('POST', $this->serverUrl($server) . '/real-upload', [], $body));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('2.0', $response->getProtocolVersion());
        self::assertSame('real-chunked', $response->getHeaderLine('X-Server'));
        $expected = str_repeat('b', 200_000);
        self::assertSame('200000:' . hash('sha256', $expected), (string) $response->getBody());
    }

    #[Test]
    public function reusesUpgradedConnectionAfterPostWithBody(): void
    {
        $connections = 0;
        $initialBody = '';
        $server = $this->startRawServer(function (Connection $connection) use (&$connections, &$initialBody): void {
            $connections++;
            $request = $this->readHttp1Request($connection);

            if ($request === null) {
                return;
            }

            $initialBody = $request['body'];
            $connection->write(
                "HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: h2c\r\n\r\n",
                2.0,
            );
            $h2 = new Http2TestConnection($connection, $this->loop);
            $h2->sendSettings(new Settings(enablePush: false));

            if ($h2->readClientPreface() !== Http2TestConnection::PREFACE) {
                return;
            }

            $initialFrame = $h2->readFrame(2.0);

            if ($initialFrame !== null) {
                $h2->handleControlFrame($initialFrame);
            }

            $h2->sendResponse(1, 200, ['X-Path' => $request['target']], 'post:' . $request['body']);

            while (($frame = $h2->readFrame(2.0)) !== null) {
                if ($h2->handleControlFrame($frame)) {
                    continue;
                }

                if ($frame->is(\Renesans\Http2\FrameType::HEADERS)) {
                    $headers = $h2->decodeHeaders($frame);
                    $parsed = $h2->buildRequest($frame->streamId, $headers, '');
                    $streamId = $frame->streamId;
                    $path = $parsed['path'];
                    Coroutine::createOn($h2->getLoop(), function () use ($h2, $streamId, $path): void {
                        delay(0.02);
                        $h2->sendResponse($streamId, 200, ['X-Path' => $path], $path);
                    });
                }
            }
        });

        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 3.0));
        $base = 'http://127.0.0.1:' . $server->getPort();

        $initial = $client->sendRequest(new Request('POST', $base . '/initial', [], 'first-body'));
        self::assertSame('2.0', $initial->getProtocolVersion());
        self::assertSame('post:first-body', (string) $initial->getBody());
        self::assertSame('first-body', $initialBody);

        $sequential = $client->sendRequest(new Request('GET', $base . '/sequential'));
        self::assertSame('2.0', $sequential->getProtocolVersion());
        self::assertSame('/sequential', (string) $sequential->getBody());

        $parallel = $this->inCoroutine(static function () use ($client, $base): array {
            $futures = [];

            foreach (['/a', '/b', '/c'] as $path) {
                $futures[$path] = async(static function () use ($client, $base, $path): string {
                    $response = $client->sendRequest(new Request('GET', $base . $path));

                    return $response->getProtocolVersion() . ':' . (string) $response->getBody();
                });
            }

            return await(Future::all($futures));
        });

        self::assertSame(['/a' => '2.0:/a', '/b' => '2.0:/b', '/c' => '2.0:/c'], $parallel);
        self::assertSame(1, $connections);
    }

    #[Test]
    public function fallsBackToHttp1KeepAliveForRequestWithBody(): void
    {
        $connections = 0;
        $requests = [];
        $server = $this->startRawServer(function (Connection $connection) use (&$connections, &$requests): void {
            $connections++;

            while (($request = $this->readHttp1Request($connection)) !== null) {
                $requests[] = $request;
                $payload = 'got:' . $request['target'] . ':' . $request['body'];
                $connection->write(
                    "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($payload) . "\r\nConnection: keep-alive\r\n\r\n" . $payload,
                    2.0,
                );
            }
        });

        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 2.0));
        $base = $this->serverUrl($server);

        $first = $client->sendRequest(new Request('POST', $base . '/first', [], 'payload'));
        self::assertSame('1.1', $first->getProtocolVersion());
        self::assertSame('got:/first:payload', (string) $first->getBody());
        self::assertSame(['h2c'], $requests[0]['headers']['upgrade'] ?? null);
        self::assertSame(['7'], $requests[0]['headers']['content-length'] ?? null);
        self::assertSame('payload', $requests[0]['body']);

        $second = $client->sendRequest(new Request('POST', $base . '/second', [], 'second-body'));
        self::assertSame('1.1', $second->getProtocolVersion());
        self::assertSame('got:/second:second-body', (string) $second->getBody());
        self::assertArrayNotHasKey('upgrade', $requests[1]['headers']);
        self::assertArrayNotHasKey('http2-settings', $requests[1]['headers']);
        self::assertSame('second-body', $requests[1]['body']);
        self::assertSame(1, $connections);
    }

    #[Test]
    public function earlyHttp1RejectionDoesNotHangAndDiscardsConnection(): void
    {
        $connections = 0;
        $state = new \stdClass();
        $state->responded = false;
        $server = $this->startRawServer(function (Connection $connection) use (&$connections, $state): void {
            $connections++;
            $head = $this->readHttp1Head($connection);

            if ($head === null) {
                return;
            }

            if ($head['target'] === '/early') {
                $connection->write(
                    "HTTP/1.1 400 Bad Request\r\nContent-Length: 8\r\nConnection: keep-alive\r\n\r\nrejected",
                    2.0,
                );
                $state->responded = true;

                return;
            }

            $connection->write(
                "HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nafter",
                2.0,
            );
        });

        $chunk = str_repeat('x', 65536);
        $body = $this->slowBodyAfterEarlyResponse($state, $chunk, 256);
        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 2.0));
        $base = $this->serverUrl($server);

        $early = $client->sendRequest(new Request('POST', $base . '/early', [], $body));
        self::assertSame(400, $early->getStatusCode());
        self::assertSame('1.1', $early->getProtocolVersion());
        self::assertSame('rejected', (string) $early->getBody());

        $after = $client->sendRequest(new Request('GET', $base . '/after'));
        self::assertSame(200, $after->getStatusCode());
        self::assertSame('after', (string) $after->getBody());
        self::assertSame(2, $connections);
    }

    #[Test]
    public function earlyHttp1RejectionWithLargeContentLengthBodyDoesNotHang(): void
    {
        $capturedHeaders = [];
        $state = new \stdClass();
        $state->responded = false;
        $server = $this->startRawServer(function (Connection $connection) use (&$capturedHeaders, $state): void {
            $head = $this->readHttp1Head($connection);

            if ($head === null) {
                return;
            }

            $capturedHeaders = $head['headers'];
            $connection->write(
                "HTTP/1.1 400 Bad Request\r\nContent-Length: 8\r\nConnection: close\r\n\r\nrejected",
                2.0,
            );
            $state->responded = true;
        });

        $size = 16 * 1024 * 1024;
        $chunk = str_repeat('y', 65536);
        $body = $this->slowBodyAfterEarlyResponse($state, $chunk, 256, $size);
        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 2.0));

        $response = $client->sendRequest(new Request('POST', $this->serverUrl($server) . '/too-large', [], $body));
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('rejected', (string) $response->getBody());
        self::assertSame((string) $size, $capturedHeaders['content-length'][0] ?? null);
        self::assertArrayNotHasKey('transfer-encoding', $capturedHeaders);
    }

    #[Test]
    public function http1EarlyRejectionDuringSlowBodyWriteReturnsResponseAndDiscardsConnection(): void
    {
        $connections = 0;
        $state = new \stdClass();
        $state->responded = false;
        $server = $this->startRawServer(function (Connection $connection) use (&$connections, $state): void {
            $connections++;
            $head = $this->readHttp1Head($connection);

            if ($head === null) {
                return;
            }

            if ($head['target'] === '/early') {
                $connection->write(
                    "HTTP/1.1 400 Bad Request\r\nContent-Length: 8\r\nConnection: keep-alive\r\n\r\nrejected",
                    2.0,
                );
                $state->responded = true;

                return;
            }

            $connection->write(
                "HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nafter",
                2.0,
            );
        });

        $chunk = str_repeat('z', 65536);
        $body = $this->slowBodyAfterEarlyResponse($state, $chunk, 256);
        $client = $this->createClient(new HttpClientOptions(http2: false, connectTimeout: 2.0, requestTimeout: 2.0));
        $base = $this->serverUrl($server);

        $early = $client->sendRequest(new Request('POST', $base . '/early', [], $body));
        self::assertSame(400, $early->getStatusCode());
        self::assertSame('1.1', $early->getProtocolVersion());
        self::assertSame('rejected', (string) $early->getBody());

        $after = $client->sendRequest(new Request('GET', $base . '/after'));
        self::assertSame(200, $after->getStatusCode());
        self::assertSame('after', (string) $after->getBody());
        self::assertSame(2, $connections);
    }

    private function slowBodyAfterEarlyResponse(
        \stdClass $state,
        string $chunk,
        int $chunks,
        ?int $size = null,
    ): StreamingTestBody {
        return new StreamingTestBody(static function () use ($state, $chunk, $chunks): \Generator {
            yield 'seed';

            while ($state->responded !== true) {
                delay(0.001);
            }

            for ($i = 0; $i < $chunks; $i++) {
                yield $chunk;
            }
        }, $size);
    }

    #[Test]
    public function bufferedGeneratorBodyUpgradesWithContentLength(): void
    {
        $captured = [];
        $server = $this->startRawServer(function (Connection $connection) use (&$captured): void {
            $request = $this->readHttp1Request($connection);

            if ($request === null) {
                return;
            }

            $captured = $request;
            $this->serveH2cUpgrade($connection, 1, static fn (): array => [200, [], 'buffered-ok']);
        });

        $body = new StreamingTestBody(static function (): \Generator {
            yield 'hello';
            yield ' ';
            yield 'world';
        });
        $client = $this->createClient(new HttpClientOptions(
            h2cUpgrade: true,
            bufferRequestBodies: true,
            connectTimeout: 2.0,
            requestTimeout: 2.0,
        ));
        $response = $client->sendRequest(new Request('POST', $this->serverUrl($server) . '/buffered', [], $body));

        self::assertSame('2.0', $response->getProtocolVersion());
        self::assertSame('buffered-ok', (string) $response->getBody());
        self::assertSame('hello world', $captured['body']);
        self::assertSame(['11'], $captured['headers']['content-length'] ?? null);
        self::assertArrayNotHasKey('transfer-encoding', $captured['headers']);
    }

    #[Test]
    public function connectionCloseAfterBodyBefore101ThrowsNetworkException(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            $this->readHttp1Request($connection);
        });

        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 2.0));
        $body = new StreamingTestBody(static function (): \Generator {
            yield 'streamed-body';
        });

        try {
            $client->sendRequest(new Request('POST', $this->serverUrl($server) . '/', [], $body));
            self::fail('Expected NetworkException');
        } catch (NetworkException $error) {
            self::assertNotInstanceOf(TimeoutException::class, $error);
            self::assertStringContainsString('closed', strtolower($error->getMessage()));
        }
    }

    #[Test]
    public function timeoutWaitingFor101WithBodyThrowsTimeoutException(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            $request = $this->readHttp1Request($connection);

            if ($request === null) {
                return;
            }

            delay(0.5);
        });

        $client = $this->createClient(new HttpClientOptions(
            h2cUpgrade: true,
            connectTimeout: 1.0,
            requestTimeout: 0.05,
        ));

        $this->expectException(TimeoutException::class);
        $client->sendRequest(new Request('POST', $this->serverUrl($server) . '/', [], 'payload'));
    }

    #[Test]
    public function rejectsInvalid101AfterRequestBody(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            $request = $this->readHttp1Request($connection);

            if ($request === null) {
                return;
            }

            $connection->write(
                "HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: websocket\r\n\r\n",
                2.0,
            );
        });

        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 2.0));

        $this->expectException(HttpClientException::class);
        $this->expectExceptionMessage('Invalid HTTP/1.1 101 response for h2c upgrade');
        $client->sendRequest(new Request('POST', $this->serverUrl($server) . '/', [], 'payload'));
    }

    #[Test]
    public function redirectWithNonRewindableBodyAfterUpgradeThrowsRequestException(): void
    {
        $streamsServed = 0;
        $server = $this->startRawServer(function (Connection $connection) use (&$streamsServed): void {
            $request = $this->readHttp1Request($connection);

            if ($request === null) {
                return;
            }

            $this->serveH2cUpgrade($connection, 1, static function () use (&$streamsServed): array {
                $streamsServed++;

                return [307, ['Location' => '/next'], ''];
            }, function (Http2TestConnection $h2) use (&$streamsServed): void {
                $next = $h2->readRequest(0.2);

                if ($next !== null) {
                    $streamsServed++;
                    $h2->sendResponse($next['streamId'], 200, [], 'unexpected');
                }
            });
        });

        $body = new StreamingTestBody(static function (): \Generator {
            yield 'unrewindable';
        });
        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 2.0));

        try {
            $client->sendRequest(new Request('POST', $this->serverUrl($server) . '/start', [], $body));
            self::fail('Expected RequestException');
        } catch (RequestException $error) {
            self::assertStringContainsString('non-rewindable', $error->getMessage());
        }

        self::assertSame(1, $streamsServed);
    }

    #[Test]
    public function redirectWithRewindableBodyAfterUpgradeResendsBodyOverHttp2(): void
    {
        $followUp = [];
        $server = $this->startRawServer(function (Connection $connection) use (&$followUp): void {
            $request = $this->readHttp1Request($connection);

            if ($request === null) {
                return;
            }

            $this->serveH2cUpgrade($connection, 1, static fn (): array => [
                307,
                ['Location' => '/next'],
                '',
            ], function (Http2TestConnection $h2) use (&$followUp): void {
                $next = $h2->readRequest(2.0);

                if ($next === null) {
                    return;
                }

                $followUp = $next;
                $h2->sendResponse($next['streamId'], 200, ['X-Path' => $next['path']], 'redone:' . $next['body']);
            });
        });

        $body = new StreamingTestBody('rewindable-body', 15, true);
        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 2.0));
        $response = $client->sendRequest(new Request('POST', $this->serverUrl($server) . '/start', [], $body));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('2.0', $response->getProtocolVersion());
        self::assertSame('/next', $response->getHeaderLine('X-Path'));
        self::assertSame('redone:rewindable-body', (string) $response->getBody());
        self::assertSame('POST', $followUp['method']);
        self::assertSame('/next', $followUp['path']);
        self::assertSame('rewindable-body', $followUp['body']);
    }

    /**
     * @return array{method: string, target: string, headers: array<string, list<string>>, body: string}|null
     */
    private function readHttp1Head(Connection $connection, float $timeout = 2.0): ?array
    {
        $requestLine = $connection->readLine(8192, $timeout);

        if ($requestLine === null) {
            return null;
        }

        $requestLine = rtrim($requestLine, "\r\n");

        if ($requestLine === '') {
            return null;
        }

        $parts = explode(' ', $requestLine, 3);
        $headers = [];

        while (true) {
            $line = $connection->readLine(8192, $timeout);

            if ($line === null) {
                return null;
            }

            $line = rtrim($line, "\r\n");

            if ($line === '') {
                break;
            }

            $colon = strpos($line, ':');

            if ($colon === false) {
                continue;
            }

            $headers[strtolower(substr($line, 0, $colon))][] = trim(substr($line, $colon + 1));
        }

        return [
            'method' => $parts[0],
            'target' => $parts[1],
            'headers' => $headers,
            'body' => '',
        ];
    }

    /**
     * @return array{method: string, target: string, headers: array<string, list<string>>, body: string}|null
     */
    private function readHttp1Request(Connection $connection, float $timeout = 2.0): ?array
    {
        $request = $this->readHttp1Head($connection, $timeout);

        if ($request === null) {
            return null;
        }

        $headers = $request['headers'];
        $body = '';

        if (strtolower($headers['transfer-encoding'][0] ?? '') === 'chunked') {
            while (true) {
                $line = $connection->readLine(8192, $timeout);

                if ($line === null) {
                    return null;
                }

                $line = trim($line);
                $semicolon = strpos($line, ';');
                $sizePart = trim($semicolon === false ? $line : substr($line, 0, $semicolon));

                if ($sizePart === '' || !ctype_xdigit($sizePart)) {
                    return null;
                }

                $size = (int) hexdec($sizePart);

                if ($size === 0) {
                    $connection->readLine(8192, $timeout);

                    break;
                }

                $body .= $connection->readExactly($size, $timeout);
                $connection->readExactly(2, $timeout);
            }
        } else {
            $length = (int) ($headers['content-length'][0] ?? 0);

            if ($length > 0) {
                $body = $connection->readExactly($length, $timeout);
            }
        }

        $request['body'] = $body;

        return $request;
    }

    /**
     * @param callable(): array{0: int, 1: array<string, string>, 2: string} $buildResponse
     * @param (callable(Http2TestConnection): void)|null $afterStreamOne
     */
    private function serveH2cUpgrade(
        Connection $connection,
        int $streamId,
        callable $buildResponse,
        ?callable $afterStreamOne = null,
    ): void {
        $connection->write(
            "HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: h2c\r\n\r\n",
            2.0,
        );
        $h2 = new Http2TestConnection($connection, $this->loop);
        $h2->sendSettings(new Settings(enablePush: false));

        if ($h2->readClientPreface() !== Http2TestConnection::PREFACE) {
            return;
        }

        $frame = $h2->readFrame(2.0);

        if ($frame !== null) {
            $h2->handleControlFrame($frame);
        }

        [$status, $headers, $body] = $buildResponse();
        $h2->sendResponse($streamId, $status, $headers, $body);

        if ($afterStreamOne !== null) {
            $afterStreamOne($h2);
        }
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function tokens(array $values): array
    {
        $tokens = [];

        foreach ($values as $value) {
            foreach (explode(',', $value) as $part) {
                $token = strtolower(trim($part));

                if ($token !== '') {
                    $tokens[] = $token;
                }
            }
        }

        return $tokens;
    }
}
