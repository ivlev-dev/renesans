<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Future;
use Renesans\Http\Client\Exception\HttpClientException;
use Renesans\Http\Client\Exception\NetworkException;
use Renesans\Http\Client\Exception\TimeoutException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\Connection;
use Renesans\Http\Client\Internal\Http2\Http2Connection;
use Renesans\Http\Client\Internal\Origin;
use Renesans\Http\Client\Internal\RequestBody;
use Renesans\Http\Client\Internal\TimeoutManager;
use Renesans\Http\Client\Internal\TransportException;
use Renesans\Http\Client\Tests\Support\Http2TestConnection;
use Renesans\Http\Message\Request;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameType;
use Renesans\Http2\GoAway;
use Renesans\Http2\Settings;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

final class Http2HardeningWaveTest extends HttpClientTestCase
{
    #[Test]
    public function advertisesPushMaxConcurrentStreamsOnlyWhenPushEnabled(): void
    {
        foreach ([true, false] as $pushEnabled) {
            $captured = null;
            $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$captured): void {
                $frame = $h2->readFrame(2.0);

                if ($frame !== null && $frame->is(FrameType::SETTINGS)) {
                    $captured = Settings::fromFrame($frame);
                }

                $request = $h2->readRequest(2.0);

                if ($request !== null) {
                    $h2->sendResponse($request['streamId'], 200, [], 'ok');
                }
            });
            $client = $this->createClient(new HttpClientOptions(
                h2c: true,
                http2Push: $pushEnabled,
            ));
            $response = $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/'));

            self::assertSame('ok', (string) $response->getBody());
            self::assertInstanceOf(Settings::class, $captured);
            self::assertSame($pushEnabled, $captured->enablePush);

            if ($pushEnabled) {
                self::assertGreaterThan(0, $captured->maxConcurrentStreams);
            } else {
                self::assertSame(0, $captured->maxConcurrentStreams);
            }
        }
    }

    #[Test]
    public function rstStreamOnOneMultiplexedStreamKeepsOtherRequestsAlive(): void
    {
        $connections = 0;
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$connections): void {
            $connections++;
            $requests = [];

            while (count($requests) < 2) {
                $frame = $h2->readFrame(2.0);

                if ($frame === null) {
                    break;
                }

                if ($h2->handleControlFrame($frame)) {
                    continue;
                }

                if ($frame->is(FrameType::HEADERS)) {
                    $headers = $h2->decodeHeaders($frame);
                    $requests[] = $h2->buildRequest($frame->streamId, $headers, '');
                }
            }

            foreach ($requests as $request) {
                if ($request['path'] === '/rst') {
                    $h2->sendRstStream($request['streamId'], ErrorCode::CANCEL);
                } else {
                    $h2->sendResponse($request['streamId'], 200, [], 'still-alive');
                }
            }

            $h2->readFrame(0.2);
        });
        $client = $this->createClient(new HttpClientOptions(h2c: true, requestTimeout: 2.0));
        $base = 'http://127.0.0.1:' . $server->getPort();

        $result = $this->inCoroutine(static function () use ($client, $base): array {
            $rst = async(static function () use ($client, $base): string {
                try {
                    return 'ok:' . (string) $client->sendRequest(new Request('GET', $base . '/rst'))->getBody();
                } catch (NetworkException) {
                    return 'rst';
                }
            });
            $ok = async(static function () use ($client, $base): string {
                return 'ok:' . (string) $client->sendRequest(new Request('GET', $base . '/ok'))->getBody();
            });

            return await(Future::all([$rst, $ok]));
        });

        self::assertSame(['rst', 'ok:still-alive'], $result);
        self::assertSame(1, $connections);
    }

    #[Test]
    public function headerTimeoutOnOneStreamDoesNotDestroyMultiplexedSession(): void
    {
        $connections = 0;
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$connections): void {
            $connections++;

            while (($request = $h2->readRequest(1.0)) !== null) {
                if ($request['path'] === '/slow') {
                    continue;
                }

                $h2->sendResponse($request['streamId'], 200, [], 'fast:' . $request['path']);
            }
        });
        $client = $this->createClient(new HttpClientOptions(
            h2c: true,
            connectTimeout: 1.0,
            requestTimeout: 0.1,
        ));
        $base = 'http://127.0.0.1:' . $server->getPort();

        $result = $this->inCoroutine(static function () use ($client, $base): array {
            $slow = async(static function () use ($client, $base): string {
                try {
                    $client->sendRequest(new Request('GET', $base . '/slow'));

                    return 'sent';
                } catch (TimeoutException) {
                    return 'timeout';
                }
            });
            $fast = async(static function () use ($client, $base): string {
                $response = $client->sendRequest(new Request('GET', $base . '/fast'));

                return (string) $response->getBody();
            });

            return await(Future::all([$slow, $fast]));
        });

        self::assertSame(['timeout', 'fast:/fast'], $result);

        $after = $client->sendRequest(new Request('GET', $base . '/after'));
        self::assertSame('fast:/after', (string) $after->getBody());
        self::assertSame(1, $connections);
    }

    #[Test]
    public function rejects101AndAllowsHeadAnd304WithLargeContentLength(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            while (($request = $h2->readRequest(2.0)) !== null) {
                if ($request['path'] === '/switch') {
                    $h2->sendHeaders($request['streamId'], [[':status', '101']]);
                    delay(0.01);

                    continue;
                }

                if ($request['method'] === 'HEAD') {
                    $h2->sendHeaders($request['streamId'], [
                        [':status', '200'],
                        ['content-length', '999999999'],
                    ], true);

                    continue;
                }

                $h2->sendHeaders($request['streamId'], [
                    [':status', '304'],
                    ['content-length', '999999999'],
                ], true);
            }
        });
        $base = 'http://127.0.0.1:' . $server->getPort();
        $client = $this->createClient(new HttpClientOptions(h2c: true, maxResponseBytes: 10));

        try {
            $client->sendRequest(new Request('GET', $base . '/switch'));
            self::fail('Expected HttpClientException for 101');
        } catch (HttpClientException $error) {
            self::assertStringContainsString('101', $error->getMessage());
            self::assertNotInstanceOf(NetworkException::class, $error);
        }

        $head = $client->sendRequest(new Request('HEAD', $base . '/resource'));
        self::assertSame(200, $head->getStatusCode());
        self::assertSame('', (string) $head->getBody());

        $notModified = $client->sendRequest(new Request('GET', $base . '/cached'));
        self::assertSame(304, $notModified->getStatusCode());
        self::assertSame('', (string) $notModified->getBody());
    }

    #[Test]
    public function rejectsHpackLimitAndMalformedBlocksWithExpectedGoAwayCodes(): void
    {
        $cases = [
            [\str_repeat("\x82", 513), ErrorCode::ENHANCE_YOUR_CALM],
            ["\x40", ErrorCode::COMPRESSION_ERROR],
        ];

        foreach ($cases as [$payload, $expectedCode]) {
            $goAwayCode = null;
            $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$goAwayCode, $payload): void {
                $request = $h2->readRequest(2.0);

                if ($request === null) {
                    return;
                }

                $h2->sendFrame(new Frame(
                    FrameType::HEADERS->value,
                    \Renesans\Http2\Flags::END_HEADERS | \Renesans\Http2\Flags::END_STREAM,
                    $request['streamId'],
                    $payload,
                ));

                while (($frame = $h2->readFrame(1.0)) !== null) {
                    if ($frame->is(FrameType::GOAWAY)) {
                        $goAwayCode = GoAway::decode($frame)['errorCode'];

                        break;
                    }
                }
            });
            $client = $this->createClient(new HttpClientOptions(h2c: true, requestTimeout: 2.0));

            try {
                $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/'));
                self::fail('Expected HttpClientException for invalid HPACK block');
            } catch (HttpClientException) {
                $this->addToAssertionCount(1);
            }

            $this->waitUntil(static function () use (&$goAwayCode): bool {
                return $goAwayCode !== null;
            });
            self::assertSame($expectedCode->value, $goAwayCode);
        }
    }

    #[Test]
    public function waitsWhenPeerMaxConcurrentStreamsIsZero(): void
    {
        $server = $this->startHttp2Server(
            function (Http2TestConnection $h2): void {
                while ($h2->readFrame(0.1) !== null) {
                }
            },
            new Settings(enablePush: false, maxConcurrentStreams: 0),
        );
        $client = $this->createClient(new HttpClientOptions(
            h2c: true,
            connectTimeout: 1.0,
            requestTimeout: 0.05,
        ));

        $this->expectException(TimeoutException::class);
        $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/blocked'));
    }

    #[Test]
    public function resumesWhenPeerRaisesMaxConcurrentStreamsFromZero(): void
    {
        $received = false;
        $server = $this->startHttp2Server(
            function (Http2TestConnection $h2) use (&$received): void {
                delay(0.05);
                $h2->sendSettings(new Settings(enablePush: false, maxConcurrentStreams: 1));
                $request = $h2->readRequest(2.0);

                if ($request !== null) {
                    $received = true;
                    $h2->sendResponse($request['streamId'], 200, [], 'resumed');
                }
            },
            new Settings(enablePush: false, maxConcurrentStreams: 0),
        );
        $client = $this->createClient(new HttpClientOptions(
            h2c: true,
            connectTimeout: 1.0,
            requestTimeout: 1.0,
        ));
        $response = $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/resume'));

        self::assertSame('resumed', (string) $response->getBody());
        self::assertTrue($received);
    }

    #[Test]
    public function pushStreamsDoNotConsumeClientConcurrentStreamSlots(): void
    {
        $connections = 0;
        $server = $this->startHttp2Server(
            function (Http2TestConnection $h2) use (&$connections): void {
                $connections++;
                $first = $h2->readRequest(2.0);

                if ($first === null) {
                    return;
                }

                $h2->sendPushPromise($first['streamId'], 2, $this->promiseHeaders($first['authority'], '/asset'));
                $h2->sendResponse($first['streamId'], 200, [], 'one');
                $second = $h2->readRequest(2.0);

                if ($second !== null) {
                    $h2->sendResponse($second['streamId'], 200, [], 'two');
                }

                $h2->readFrame(0.2);
            },
            new Settings(enablePush: false, maxConcurrentStreams: 1),
        );
        $client = $this->createClient(new HttpClientOptions(
            h2c: true,
            http2Push: true,
            requestTimeout: 0.5,
        ));
        $base = 'http://127.0.0.1:' . $server->getPort();
        $first = $client->sendRequest(new Request('GET', $base . '/one'));
        self::assertSame('one', (string) $first->getBody());

        $second = $client->sendRequest(new Request('GET', $base . '/two'));
        self::assertSame('two', (string) $second->getBody());
        self::assertSame(1, $connections);
    }

    #[Test]
    public function asyncPushHandlerCanReentrantlySendRequest(): void
    {
        $connections = 0;
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$connections): void {
            $connections++;
            $first = $h2->readRequest(2.0);

            if ($first === null) {
                return;
            }

            $h2->sendPushPromise($first['streamId'], 2, $this->promiseHeaders($first['authority'], '/asset'));
            $h2->sendResponse(2, 200, ['X-Push' => 'yes'], 'asset-body');
            $h2->sendResponse($first['streamId'], 200, [], 'main-body');
            $second = $h2->readRequest(2.0);

            if ($second !== null) {
                $h2->sendResponse($second['streamId'], 200, [], 'nested-ok');
            }

            $h2->readFrame(0.2);
        });
        $base = 'http://127.0.0.1:' . $server->getPort();
        $client = $this->createClient(new HttpClientOptions(
            h2c: true,
            http2Push: true,
            requestTimeout: 1.0,
        ));
        $pushCalls = 0;
        $nestedBody = null;
        $client->onPush(function (RequestInterface $request, ResponseInterface $response) use (
            $client,
            $base,
            &$pushCalls,
            &$nestedBody,
        ): void {
            $pushCalls++;
            $nested = $client->sendRequest(new Request('GET', $base . '/nested'));
            $nestedBody = (string) $nested->getBody();
        });

        $main = $client->sendRequest(new Request('GET', $base . '/index'));
        self::assertSame('main-body', (string) $main->getBody());

        $this->waitUntil(static function () use (&$nestedBody, &$pushCalls): bool {
            return $pushCalls === 1 && $nestedBody !== null;
        });

        self::assertSame('nested-ok', $nestedBody);
        self::assertSame(1, $connections);
    }

    #[Test]
    public function idleSweepClosesIdleHttp2ConnectionsAndReleasesSlots(): void
    {
        $connections = 0;
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$connections): void {
            $connections++;

            while (($request = $h2->readRequest(2.0)) !== null) {
                $h2->sendResponse($request['streamId'], 200, [], 'ok');
            }
        });
        $client = $this->createClient(new HttpClientOptions(
            h2c: true,
            idleTimeout: 0.03,
            idleSweepInterval: 0.01,
            maxConnectionsPerOrigin: 1,
            connectTimeout: 1.0,
            requestTimeout: 1.0,
        ));
        $base = 'http://127.0.0.1:' . $server->getPort();
        $first = $client->sendRequest(new Request('GET', $base . '/first'));
        self::assertSame('ok', (string) $first->getBody());
        self::assertSame(1, $connections);

        $this->inCoroutine(static function (): void {
            delay(0.15);
        });

        self::assertSame(0, $server->getConnectionCount());

        $second = $client->sendRequest(new Request('GET', $base . '/second'));
        self::assertSame('ok', (string) $second->getBody());
        self::assertSame(2, $connections);
    }

    #[Test]
    public function streamSlotWaitWithoutDeadlineTimesOutAndCleansUpWaiters(): void
    {
        $server = $this->startHttp2Server(
            static function (Http2TestConnection $h2): void {
                delay(0.5);
            },
            new Settings(enablePush: false, maxConcurrentStreams: 0),
        );
        $options = new HttpClientOptions(
            h2c: true,
            connectTimeout: 1.0,
            requestTimeout: 0.05,
        );
        $origin = new Origin('http', '127.0.0.1', $server->getPort());
        $base = 'http://127.0.0.1:' . $server->getPort();

        $this->inCoroutine(function () use ($options, $origin, $base): void {
            $timeouts = new TimeoutManager($this->loop);
            $connection = Connection::connect(
                $origin,
                $options,
                hrtime(true) + 1_000_000_000,
                $this->loop,
                $timeouts,
            );
            $h2 = new Http2Connection($connection, $options, $this->loop, null, $origin, $timeouts);
            $waiterProperty = new \ReflectionProperty(Http2Connection::class, 'slotWaiters');

            try {
                $h2->start(hrtime(true) + 1_000_000_000);
                $request = new Request('GET', $base . '/blocked');
                $body = RequestBody::fromRequest($request, $options);
                $started = hrtime(true);

                try {
                    $h2->sendRequest($request, $body, null);
                    self::fail('Expected timeout waiting for stream slot');
                } catch (TransportException $error) {
                    self::assertTrue($error->isTimeout());
                    self::assertLessThan(0.5, (hrtime(true) - $started) / 1_000_000_000);
                }

                self::assertSame([], $waiterProperty->getValue($h2));

                $cancelRequest = new Request('GET', $base . '/cancelled');
                $cancelBody = RequestBody::fromRequest($cancelRequest, $options);
                $coroutine = Coroutine::createOn(
                    $this->loop,
                    static function () use ($h2, $cancelRequest, $cancelBody): void {
                        $h2->sendRequest($cancelRequest, $cancelBody, null);
                    },
                );
                delay(0.01);
                $coroutine->cancel();

                try {
                    await($coroutine->getFuture());
                    self::fail('Expected cancelled stream slot wait');
                } catch (OperationCancelledException) {
                    $this->addToAssertionCount(1);
                }

                self::assertSame([], $waiterProperty->getValue($h2));
            } finally {
                $h2->close();
                $connection->close();
                $timeouts->close();
            }
        });
    }

    #[Test]
    public function rejectsControlCharactersInHttp2ResponseHeaders(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendHeaders($request['streamId'], [
                [':status', '200'],
                ['x-bad', "value\x00bad"],
            ]);
            $h2->sendData($request['streamId'], 'body', true);
        });
        $client = $this->createClient(new HttpClientOptions(h2c: true));

        $this->expectException(HttpClientException::class);
        $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/'));
    }

    #[Test]
    public function h2cPreservesCompressionHeadersForNoBodyResponsesAndEmptyEncodedBody(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            while (($request = $h2->readRequest(2.0)) !== null) {
                $path = $request['path'];

                if ($path === '/head') {
                    $h2->sendHeaders($request['streamId'], [
                        [':status', '200'],
                        ['content-encoding', 'gzip'],
                        ['content-length', '321'],
                    ], true);

                    continue;
                }

                if ($path === '/304') {
                    $h2->sendHeaders($request['streamId'], [
                        [':status', '304'],
                        ['content-encoding', 'br'],
                        ['content-length', '654'],
                    ], true);

                    continue;
                }

                if ($path === '/204') {
                    $h2->sendHeaders($request['streamId'], [
                        [':status', '204'],
                        ['content-encoding', 'zstd'],
                        ['content-length', '987'],
                    ], true);

                    continue;
                }

                $coding = match ($path) {
                    '/empty-gzip' => 'gzip',
                    '/empty-br' => 'br',
                    '/empty-zstd' => 'zstd',
                    default => 'identity',
                };
                $h2->sendHeaders($request['streamId'], [
                    [':status', '200'],
                    ['content-encoding', $coding],
                    ['content-length', '0'],
                ], true);
            }
        });
        $base = 'http://127.0.0.1:' . $server->getPort();

        foreach ([8192, 0] as $threshold) {
            $client = $this->createClient(new HttpClientOptions(
                h2c: true,
                responseBufferThreshold: $threshold,
            ));

            $head = $client->sendRequest(new Request('HEAD', $base . '/head'));
            self::assertSame(200, $head->getStatusCode());
            self::assertSame('gzip', $head->getHeaderLine('Content-Encoding'));
            self::assertSame('321', $head->getHeaderLine('Content-Length'));
            self::assertSame('', (string) $head->getBody());

            $notModified = $client->sendRequest(new Request('GET', $base . '/304'));
            self::assertSame(304, $notModified->getStatusCode());
            self::assertSame('br', $notModified->getHeaderLine('Content-Encoding'));
            self::assertSame('654', $notModified->getHeaderLine('Content-Length'));
            self::assertSame('', (string) $notModified->getBody());

            $noContent = $client->sendRequest(new Request('GET', $base . '/204'));
            self::assertSame(204, $noContent->getStatusCode());
            self::assertSame('zstd', $noContent->getHeaderLine('Content-Encoding'));
            self::assertSame('987', $noContent->getHeaderLine('Content-Length'));
            self::assertSame('', (string) $noContent->getBody());

            foreach (['gzip', 'br', 'zstd'] as $coding) {
                $empty = $client->sendRequest(new Request('GET', $base . '/empty-' . $coding));
                self::assertSame(200, $empty->getStatusCode());
                self::assertSame($coding, $empty->getHeaderLine('Content-Encoding'));
                self::assertSame('0', $empty->getHeaderLine('Content-Length'));
                self::assertSame('', (string) $empty->getBody());
            }
        }
    }

    private function waitUntil(callable $condition, float $timeout = 3.0): void
    {
        $this->inCoroutine(static function () use ($condition, $timeout): void {
            $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);

            while (!$condition()) {
                if (hrtime(true) >= $deadline) {
                    throw new \RuntimeException('Condition was not met in time');
                }

                delay(0.01);
            }
        }, $timeout + 1.0);
    }

    /**
     * @param array<string, string> $extra
     * @return list<array{0: string, 1: string}>
     */
    private function promiseHeaders(
        string $authority,
        string $path,
        string $method = 'GET',
        array $extra = [],
        string $scheme = 'http',
    ): array {
        $headers = [
            [':method', $method],
            [':scheme', $scheme],
            [':authority', $authority],
            [':path', $path],
        ];

        foreach ($extra as $name => $value) {
            $headers[] = [strtolower($name), $value];
        }

        return $headers;
    }
}
