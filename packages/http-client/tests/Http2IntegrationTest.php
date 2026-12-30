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
use Renesans\Http\Client\Internal\ResponseBodyStream;
use Renesans\Http\Client\Tests\Support\Http2TestConnection;
use Renesans\Http\Client\Tests\Support\StreamingTestBody;
use Renesans\Http\Message\Request;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameType;
use Renesans\Http2\Ping;
use Renesans\Http2\Settings;
use Renesans\Http2\WindowUpdate;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

final class Http2IntegrationTest extends HttpClientTestCase
{
    #[Test]
    public function sendsGetAndPostOverH2cAndReusesConnection(): void
    {
        $connections = 0;
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$connections): void {
            $connections++;

            while (($request = $h2->readRequest(2.0)) !== null) {
                if ($request['path'] === '/post') {
                    $h2->sendResponse(
                        $request['streamId'],
                        200,
                        ['X-Method' => $request['method'], 'X-Content-Type' => $request['headers']['content-type'][0] ?? ''],
                        $request['body'],
                    );
                } else {
                    $h2->sendResponse(
                        $request['streamId'],
                        200,
                        ['X-Method' => $request['method'], 'X-Multi' => ['a', 'b']],
                        'path:' . $request['path'],
                    );
                }
            }
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true));
        $base = 'http://127.0.0.1:' . $server->getPort();

        $get = $client->sendRequest(new Request('GET', $base . '/hello?x=1', ['X-Custom' => 'v']));
        self::assertSame(200, $get->getStatusCode());
        self::assertSame('2.0', $get->getProtocolVersion());
        self::assertSame('GET', $get->getHeaderLine('X-Method'));
        self::assertSame(['a', 'b'], $get->getHeader('X-Multi'));
        self::assertSame('path:/hello?x=1', (string) $get->getBody());

        $post = $client->sendRequest(new Request(
            'POST',
            $base . '/post',
            ['Content-Type' => 'text/plain'],
            new StreamingTestBody('payload', 7),
        ));
        self::assertSame(200, $post->getStatusCode());
        self::assertSame('POST', $post->getHeaderLine('X-Method'));
        self::assertSame('text/plain', $post->getHeaderLine('X-Content-Type'));
        self::assertSame('payload', (string) $post->getBody());
        self::assertSame(1, $connections);
    }

    #[Test]
    public function allowsOnlyHttp1WhenH2cIsDisabled(): void
    {
        $server = $this->startRawServer(function (\Renesans\Server\Connection $connection): void {
            $request = $this->readServerRequest($connection);

            if ($request === null) {
                return;
            }

            $connection->write("HTTP/1.1 200 OK\r\nContent-Length: 6\r\n\r\nhttp11", 2.0);
        });

        $client = $this->createClient();
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/'));

        self::assertSame('1.1', $response->getProtocolVersion());
        self::assertSame('http11', (string) $response->getBody());
    }

    #[Test]
    public function multiplexesParallelStreamsOnSingleConnection(): void
    {
        $connections = 0;
        $log = [];
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$connections, &$log): void {
            $connections++;

            while (($frame = $h2->readFrame(2.0)) !== null) {
                if ($h2->handleControlFrame($frame)) {
                    continue;
                }

                if ($frame->is(FrameType::HEADERS)) {
                    $headers = $h2->decodeHeaders($frame);
                    $request = $h2->buildRequest($frame->streamId, $headers, '');
                    $streamId = $frame->streamId;
                    $path = $request['path'];
                    $log[] = 'start:' . $path;
                    Coroutine::createOn($h2->getLoop(), function () use ($h2, $streamId, $path, &$log): void {
                        delay(0.03);
                        $log[] = 'end:' . $path;
                        $h2->sendResponse($streamId, 200, ['X-Path' => $path], $path);
                    });
                }
            }
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true));
        $base = 'http://127.0.0.1:' . $server->getPort();

        $bodies = $this->inCoroutine(static function () use ($client, $base): array {
            $futures = [];

            foreach (['/a', '/b', '/c'] as $path) {
                $futures[$path] = async(static function () use ($client, $base, $path): string {
                    $response = $client->sendRequest(new Request('GET', $base . $path));

                    return (string) $response->getBody();
                });
            }

            $responses = await(Future::all($futures));

            return $responses;
        });

        self::assertSame(['/a' => '/a', '/b' => '/b', '/c' => '/c'], $bodies);
        self::assertSame(1, $connections);
        $firstThree = array_slice($log, 0, 3);

        foreach ($firstThree as $entry) {
            self::assertStringStartsWith('start:', $entry);
        }
    }

    #[Test]
    public function streamsLargeRequestBodyUsingDataFramesAndFlowControl(): void
    {
        $received = ['body' => '', 'dataFrames' => 0, 'contentLength' => null];
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$received): void {
            $streamId = null;
            $headers = [];

            while (($frame = $h2->readFrame(5.0)) !== null) {
                if ($h2->handleControlFrame($frame)) {
                    continue;
                }

                if ($frame->is(FrameType::HEADERS)) {
                    $streamId = $frame->streamId;
                    $headers = $h2->decodeHeaders($frame);
                    $request = $h2->buildRequest($streamId, $headers, '');
                    $received['contentLength'] = $request['headers']['content-length'][0] ?? null;

                    if ($frame->hasFlag(Flags::END_STREAM)) {
                        $h2->sendResponse($streamId, 200, [], '0');

                        return;
                    }
                } elseif ($frame->is(FrameType::DATA) && $frame->streamId === $streamId) {
                    $flowLength = strlen($frame->payload);
                    $received['body'] .= $h2->extractDataPayload($frame);
                    $received['dataFrames']++;
                    $h2->sendWindowUpdate($frame->streamId, $flowLength);
                    $h2->sendWindowUpdate(0, $flowLength);

                    if ($frame->hasFlag(Flags::END_STREAM)) {
                        $h2->sendResponse($streamId, 200, [], (string) strlen($received['body']));

                        return;
                    }
                }
            }
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true));
        $expected = str_repeat('q', 200_000);
        $body = new StreamingTestBody(static function (): \Generator {
            for ($i = 0; $i < 40; $i++) {
                yield str_repeat('q', 5000);
            }
        });
        $response = $client->sendRequest(new Request(
            'POST',
            'http://127.0.0.1:' . $server->getPort() . '/upload',
            [],
            $body,
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('200000', (string) $response->getBody());
        self::assertSame($expected, $received['body']);
        self::assertGreaterThan(1, $received['dataFrames']);
        self::assertNull($received['contentLength']);
    }

    #[Test]
    public function streamsLargeResponseWithFlowControlAndWindowUpdates(): void
    {
        $payload = str_repeat('r', 100_000);
        $updates = 0;
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use ($payload, &$updates): void {
            $request = $h2->readRequest(5.0);

            if ($request === null) {
                return;
            }

            $streamId = $request['streamId'];
            $h2->sendHeaders($streamId, [
                [':status', '200'],
                ['content-length', (string) strlen($payload)],
            ]);

            $connectionWindow = 65535;
            $streamWindow = 65535;
            $offset = 0;
            $length = strlen($payload);

            while ($offset < $length) {
                $available = min($connectionWindow, $streamWindow, 16384);

                if ($available > 0) {
                    $take = min($available, $length - $offset);
                    $chunk = substr($payload, $offset, $take);
                    $offset += $take;
                    $connectionWindow -= $take;
                    $streamWindow -= $take;
                    $h2->sendData($streamId, $chunk, $offset >= $length);

                    continue;
                }

                $frame = $h2->readFrame(5.0);

                if ($frame === null) {
                    return;
                }

                if ($h2->handleControlFrame($frame)) {
                    continue;
                }

                if ($frame->is(FrameType::WINDOW_UPDATE)) {
                    $info = WindowUpdate::decode($frame);
                    $updates++;

                    if ($info['streamId'] === 0) {
                        $connectionWindow += $info['increment'];
                    } elseif ($info['streamId'] === $streamId) {
                        $streamWindow += $info['increment'];
                    }
                }
            }
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true));
        $response = $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/large'));
        $body = $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertInstanceOf(ResponseBodyStream::class, $body);
        self::assertSame(strlen($payload), $body->getSize());
        self::assertSame(substr($payload, 0, 10), $body->read(10));
        $rest = $body->getContents();
        self::assertSame($payload, substr($payload, 0, 10) . $rest);
        self::assertGreaterThan(0, $updates);
    }

    #[Test]
    public function handlesSettingsPingAckAndInformationalResponses(): void
    {
        $pingAck = false;
        $settingsAck = false;
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$pingAck, &$settingsAck): void {
            $h2->sendSettings(new Settings(enablePush: false, maxConcurrentStreams: 100, initialWindowSize: 65535));
            $h2->sendPing('12345678');

            $request = null;
            $streamId = null;

            while (($frame = $h2->readFrame(3.0)) !== null) {
                if ($frame->is(FrameType::SETTINGS)) {
                    if (Settings::isAck($frame)) {
                        $settingsAck = true;
                    } else {
                        $h2->sendSettingsAck();
                    }

                    continue;
                }

                if ($frame->is(FrameType::PING)) {
                    $ping = Ping::decode($frame);

                    if ($ping['ack']) {
                        $pingAck = true;
                    } else {
                        $h2->sendPing($ping['opaqueData'], true);
                    }

                    continue;
                }

                if ($frame->is(FrameType::HEADERS)) {
                    $streamId = $frame->streamId;
                    $headers = $h2->decodeHeaders($frame);
                    $request = $h2->buildRequest($streamId, $headers, '');
                }

                if ($request !== null && $pingAck && $settingsAck) {
                    $h2->sendHeaders($streamId, [[':status', '103'], ['link', '</style.css>; rel=preload']]);
                    $h2->sendResponse($streamId, 200, [], 'final');

                    return;
                }
            }
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true));
        $response = $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('final', (string) $response->getBody());
        self::assertFalse($response->hasHeader('Link'));
        self::assertTrue($pingAck);
        self::assertTrue($settingsAck);
    }

    #[Test]
    public function headResponseOverHttp2HasEmptyBody(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendHeaders($request['streamId'], [
                [':status', '200'],
                ['content-length', '123'],
            ], true);
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true));
        $response = $client->sendRequest(new Request('HEAD', 'http://127.0.0.1:' . $server->getPort() . '/'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    #[Test]
    public function handlesGoAwayAndOpensNewConnection(): void
    {
        $connections = 0;
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$connections): void {
            $connections++;
            $current = $connections;
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendResponse($request['streamId'], 200, [], $current === 1 ? 'first' : 'second');

            if ($current === 1) {
                $h2->sendGoAway($request['streamId'], ErrorCode::NO_ERROR);
            }
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true));
        $base = 'http://127.0.0.1:' . $server->getPort();

        $first = $client->sendRequest(new Request('GET', $base . '/one'));
        self::assertSame('first', (string) $first->getBody());
        $this->inCoroutine(static function (): void {
            delay(0.02);
        });
        $second = $client->sendRequest(new Request('GET', $base . '/two'));

        self::assertSame('second', (string) $second->getBody());
        self::assertSame(2, $connections);
    }

    #[Test]
    public function rejectsStreamsAboveGoAwayLastStreamId(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendGoAway(0, ErrorCode::NO_ERROR);
            $h2->readFrame(0.5);
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true));

        $this->expectException(NetworkException::class);
        $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/gone'));
    }

    #[Test]
    public function handlesRstStreamAndProtocolErrors(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            if ($request['path'] === '/rst') {
                $h2->sendRstStream($request['streamId'], ErrorCode::CANCEL);
            } else {
                $h2->sendHeaders($request['streamId'], [
                    [':status', '200'],
                    ['connection', 'close'],
                ]);
                $h2->sendData($request['streamId'], 'bad', true);
            }
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true));
        $base = 'http://127.0.0.1:' . $server->getPort();

        try {
            $client->sendRequest(new Request('GET', $base . '/rst'));
            self::fail('Expected NetworkException');
        } catch (NetworkException $error) {
            self::assertNotInstanceOf(TimeoutException::class, $error);
        }

        $this->expectException(HttpClientException::class);
        $client->sendRequest(new Request('GET', $base . '/bad-header'));
    }

    #[Test]
    public function enforcesHttp2HeaderSizeLimit(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendResponse($request['streamId'], 200, ['X-Long' => str_repeat('a', 200)], 'ok');
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true, maxHeaderBytes: 64));

        $this->expectException(HttpClientException::class);
        $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/'));
    }

    #[Test]
    public function followsRedirectsOverHttp2IncludingRewindableBody(): void
    {
        $connections = 0;
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$connections): void {
            $connections++;

            while (($request = $h2->readRequest(2.0)) !== null) {
                if ($request['path'] === '/start') {
                    $h2->sendResponse($request['streamId'], 307, ['Location' => '/final'], '');
                } else {
                    $h2->sendResponse(
                        $request['streamId'],
                        200,
                        ['X-Method' => $request['method']],
                        'final:' . $request['body'],
                    );
                }
            }
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true));
        $response = $client->sendRequest(new Request(
            'POST',
            'http://127.0.0.1:' . $server->getPort() . '/start',
            [],
            new StreamingTestBody('data', 4, true),
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('POST', $response->getHeaderLine('X-Method'));
        self::assertSame('final:data', (string) $response->getBody());
        self::assertSame(1, $connections);
    }

    #[Test]
    public function redirectWithNonRewindableBodyOverHttp2ThrowsRequestException(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendResponse($request['streamId'], 307, ['Location' => '/final'], '');
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true));
        $body = new StreamingTestBody(static function (): \Generator {
            yield 'stream';
        });

        $this->expectException(\Renesans\Http\Client\Exception\RequestException::class);
        $client->sendRequest(new Request(
            'POST',
            'http://127.0.0.1:' . $server->getPort() . '/start',
            [],
            $body,
        ));
    }

    #[Test]
    public function connectionCloseMidBodyThrowsNetworkException(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendHeaders($request['streamId'], [
                [':status', '200'],
                ['content-length', '100000'],
            ]);
            $h2->sendData($request['streamId'], 'abc');
            delay(0.1);
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true));
        $response = $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/close'));
        self::assertSame('abc', $response->getBody()->read(3));

        $this->expectException(NetworkException::class);
        $response->getBody()->read(5);
    }

    #[Test]
    public function http2BodyTimeoutThrowsTimeoutException(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendHeaders($request['streamId'], [
                [':status', '200'],
                ['content-length', '100000'],
            ]);
            $h2->sendData($request['streamId'], 'abc');
            delay(0.3);
            $h2->sendData($request['streamId'], 'defghij', true);
        });

        $client = $this->createClient(new HttpClientOptions(
            h2c: true,
            connectTimeout: 1.0,
            requestTimeout: 0.05,
        ));
        $response = $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/slow'));
        self::assertSame('abc', $response->getBody()->read(3));

        $this->expectException(TimeoutException::class);
        $response->getBody()->read(5);
    }
}
