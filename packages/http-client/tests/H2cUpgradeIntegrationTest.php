<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Future;
use Renesans\Http\Client\Exception\HttpClientException;
use Renesans\Http\Client\Exception\NetworkException;
use Renesans\Http\Client\Exception\TimeoutException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Tests\Support\Http2TestConnection;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameType;
use Renesans\Http2\Settings;
use Renesans\Server\Connection;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

final class H2cUpgradeIntegrationTest extends HttpClientTestCase
{
    #[Test]
    public function upgradesGetAndServesStreamOneOverHttp2(): void
    {
        $captured = [];
        $clientSettingsFrame = null;
        $serverSettingsAck = false;
        $server = $this->startRawServer(function (Connection $connection) use (
            &$captured,
            &$clientSettingsFrame,
            &$serverSettingsAck,
        ): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            $captured = $request;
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

            if ($frame !== null && $frame->is(FrameType::SETTINGS)) {
                $clientSettingsFrame = $frame;

                if (!$frame->hasFlag(Flags::ACK)) {
                    $h2->sendSettingsAck();
                    $serverSettingsAck = true;
                }
            }

            $h2->sendResponse(1, 200, ['X-Upgrade' => 'yes'], 'upgraded-body');
        });

        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 2.0));
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/upgrade?x=1', ['X-Custom' => 'v']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('2.0', $response->getProtocolVersion());
        self::assertSame('upgraded-body', (string) $response->getBody());
        self::assertSame('yes', $response->getHeaderLine('X-Upgrade'));

        self::assertSame('GET', $captured['method']);
        self::assertSame('/upgrade?x=1', $captured['target']);
        $headers = $captured['headers'];
        self::assertSame(['v'], $headers['x-custom'] ?? null);
        self::assertSame(['h2c'], $headers['upgrade'] ?? null);
        self::assertSame('127.0.0.1:' . $server->getPort(), $headers['host'][0] ?? null);
        $connectionTokens = $this->tokens($headers['connection'] ?? []);
        self::assertContains('upgrade', $connectionTokens);
        self::assertContains('http2-settings', $connectionTokens);
        self::assertArrayNotHasKey('content-length', $headers);

        $encoded = $headers['http2-settings'][0] ?? '';
        self::assertNotSame('', $encoded);
        self::assertStringNotContainsString('=', $encoded);
        $payload = $this->decodeSettings($encoded);
        self::assertSame(0, strlen($payload) % 6);
        $settings = Settings::fromFrame(new Frame(FrameType::SETTINGS->value, 0, 0, $payload));
        self::assertSame(65535, $settings->initialWindowSize);
        self::assertSame(16384, $settings->maxFrameSize);
        self::assertFalse($settings->enablePush);

        self::assertNotNull($clientSettingsFrame);
        self::assertFalse($clientSettingsFrame->hasFlag(Flags::ACK));
        self::assertSame($payload, $clientSettingsFrame->payload);
        self::assertTrue($serverSettingsAck);
    }

    #[Test]
    public function reusesUpgradedConnectionForSequentialAndParallelRequests(): void
    {
        $connections = 0;
        $server = $this->startRawServer(function (Connection $connection) use (&$connections): void {
            $connections++;
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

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

            $h2->sendResponse(1, 200, ['X-Path' => $request['target']], $request['target']);

            while (($frame = $h2->readFrame(2.0)) !== null) {
                if ($h2->handleControlFrame($frame)) {
                    continue;
                }

                if ($frame->is(FrameType::HEADERS)) {
                    $headers = $h2->decodeHeaders($frame);
                    $parsed = $h2->buildRequest($frame->streamId, $headers, '');
                    $streamId = $frame->streamId;
                    $path = $parsed['path'];
                    Coroutine::createOn($h2->getLoop(), function () use ($h2, $streamId, $path): void {
                        delay(0.03);
                        $h2->sendResponse($streamId, 200, ['X-Path' => $path], $path);
                    });
                }
            }
        });

        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 3.0));
        $base = 'http://127.0.0.1:' . $server->getPort();

        $initial = $client->sendRequest(new Request('GET', $base . '/initial'));
        self::assertSame('2.0', $initial->getProtocolVersion());
        self::assertSame('/initial', (string) $initial->getBody());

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
    public function fallsBackToHttp1WhenServerIgnoresUpgrade(): void
    {
        $connections = 0;
        $requests = [];
        $server = $this->startRawServer(function (Connection $connection) use (&$connections, &$requests): void {
            $connections++;

            while (($request = $this->readServerRequest($connection)) !== null) {
                $requests[] = $request;

                if ($request['target'] === '/first') {
                    $connection->write(
                        "HTTP/1.1 200 OK\r\nContent-Length: 8\r\nConnection: keep-alive\r\n\r\nfallback",
                        2.0,
                    );
                } else {
                    $connection->write(
                        "HTTP/1.1 200 OK\r\nContent-Length: 6\r\nConnection: keep-alive\r\n\r\nsecond",
                        2.0,
                    );
                }
            }
        });

        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 2.0));
        $base = $this->serverUrl($server);

        $first = $client->sendRequest(new Request('GET', $base . '/first'));
        self::assertSame('1.1', $first->getProtocolVersion());
        self::assertSame('fallback', (string) $first->getBody());
        self::assertSame(['h2c'], $requests[0]['headers']['upgrade'] ?? null);
        self::assertArrayHasKey('http2-settings', $requests[0]['headers']);

        $second = $client->sendRequest(new Request('GET', $base . '/second'));
        self::assertSame('1.1', $second->getProtocolVersion());
        self::assertSame('second', (string) $second->getBody());
        self::assertArrayNotHasKey('upgrade', $requests[1]['headers']);
        self::assertArrayNotHasKey('http2-settings', $requests[1]['headers']);
        self::assertSame(1, $connections);
    }

    #[Test]
    public function rejects101ResponseWithInvalidUpgradeHeaders(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            $request = $this->readServerRequest($connection);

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
        $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/'));
    }

    #[Test]
    public function connectionCloseAfter101ThrowsNetworkException(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            $connection->write(
                "HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: h2c\r\n\r\n",
                2.0,
            );
        });

        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 2.0));

        try {
            $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/'));
            self::fail('Expected NetworkException');
        } catch (NetworkException $error) {
            self::assertNotInstanceOf(TimeoutException::class, $error);
        }
    }

    #[Test]
    public function rstStreamOnUpgradedStreamOneThrowsNetworkException(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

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

            $h2->sendRstStream(1, ErrorCode::CANCEL);
            $h2->readFrame(0.5);
        });

        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 2.0));

        $this->expectException(NetworkException::class);
        $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/'));
    }

    #[Test]
    public function goAwayOnUpgradedStreamOneThrowsNetworkException(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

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

            $h2->sendGoAway(0, ErrorCode::NO_ERROR);
            $h2->readFrame(0.5);
        });

        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 2.0));

        $this->expectException(NetworkException::class);
        $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/'));
    }

    #[Test]
    public function timeoutWaitingForUpgradedStreamOneThrowsTimeoutException(): void
    {
        $server = $this->startRawServer(function (Connection $connection): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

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

            delay(0.5);
        });

        $client = $this->createClient(new HttpClientOptions(
            h2cUpgrade: true,
            connectTimeout: 1.0,
            requestTimeout: 0.05,
        ));

        $this->expectException(TimeoutException::class);
        $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/'));
    }

    #[Test]
    public function optionIsDisabledByDefaultAndDoesNotChangeHttp1Behavior(): void
    {
        $captured = [];
        $server = $this->startRawServer(function (Connection $connection) use (&$captured): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            $captured = $request;
            $connection->write("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok", 2.0);
        });

        $client = $this->createClient();
        self::assertTrue($client->getOptions()->http2);
        self::assertFalse($client->getOptions()->h2c);
        self::assertFalse($client->getOptions()->h2cUpgrade);

        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/plain'));
        self::assertSame('1.1', $response->getProtocolVersion());
        self::assertSame('ok', (string) $response->getBody());
        self::assertIsArray($captured['headers']);
        self::assertArrayNotHasKey('upgrade', $captured['headers']);
        self::assertArrayNotHasKey('http2-settings', $captured['headers']);
    }

    #[Test]
    public function requestWithBodyAttemptsUpgradeAndFallsBackToHttp1(): void
    {
        $captured = [];
        $server = $this->startRawServer(function (Connection $connection) use (&$captured): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            $captured = $request;
            $connection->write("HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\nbody", 2.0);
        });

        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true));
        $response = $client->sendRequest(new Request(
            'POST',
            $this->serverUrl($server) . '/post',
            ['Content-Type' => 'text/plain'],
            'payload',
        ));

        self::assertSame('1.1', $response->getProtocolVersion());
        self::assertSame('body', (string) $response->getBody());
        self::assertSame('payload', $captured['body']);
        self::assertSame(['7'], $captured['headers']['content-length'] ?? null);
        self::assertSame(['h2c'], $captured['headers']['upgrade'] ?? null);
        self::assertArrayHasKey('http2-settings', $captured['headers']);
    }

    #[Test]
    public function h2cPriorKnowledgeTakesPrecedenceOverUpgrade(): void
    {
        $connections = 0;
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$connections): void {
            $connections++;
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendResponse($request['streamId'], 200, ['X-Path' => $request['path']], $request['path']);
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true, h2cUpgrade: true));
        $response = $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/prior'));

        self::assertSame('2.0', $response->getProtocolVersion());
        self::assertSame('/prior', (string) $response->getBody());
        self::assertSame(1, $connections);
    }

    #[Test]
    public function goAwayAfterUpgradeOpensNewConnection(): void
    {
        $connections = 0;
        $server = $this->startRawServer(function (Connection $connection) use (&$connections): void {
            $connections++;
            $current = $connections;
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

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

            $h2->sendResponse(1, 200, [], 'connection-' . $current);

            if ($current === 1) {
                $h2->sendGoAway(1, ErrorCode::NO_ERROR);
            }

            $h2->readFrame(0.5);
        });

        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 2.0));
        $base = 'http://127.0.0.1:' . $server->getPort();

        $first = $client->sendRequest(new Request('GET', $base . '/one'));
        self::assertSame('2.0', $first->getProtocolVersion());
        self::assertSame('connection-1', (string) $first->getBody());
        $this->inCoroutine(static function (): void {
            delay(0.02);
        });
        $second = $client->sendRequest(new Request('GET', $base . '/two'));

        self::assertSame('2.0', $second->getProtocolVersion());
        self::assertSame('connection-2', (string) $second->getBody());
        self::assertSame(2, $connections);
    }

    #[Test]
    public function upgradesAgainstRealHttpServer(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static fn (): Response => new Response(200, ['X-Server' => 'h2c'], 'real-server'));

        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, connectTimeout: 2.0, requestTimeout: 2.0));
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/upgrade'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('2.0', $response->getProtocolVersion());
        self::assertSame('h2c', $response->getHeaderLine('X-Server'));
        self::assertSame('real-server', (string) $response->getBody());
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

    private function decodeSettings(string $encoded): string
    {
        $normalized = strtr($encoded, '-_', '+/');
        $padding = (4 - (strlen($normalized) % 4)) % 4;
        $decoded = base64_decode($normalized . str_repeat('=', $padding), true);

        if ($decoded === false) {
            self::fail('HTTP2-Settings header is not valid base64url');
        }

        return $decoded;
    }
}
