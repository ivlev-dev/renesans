<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Coroutine\Future;
use Renesans\Http\Client\Exception\HttpClientException;
use Renesans\Http\Client\Exception\NetworkException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Tests\Support\Http2TestConnection;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http\PushRequest;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\FrameType;
use Renesans\Http2\RstStream;
use Renesans\Http2\WindowUpdate;
use Renesans\Server\ServerOptions;
use Renesans\Server\TlsOptions;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

final class Http2PushIntegrationTest extends HttpClientTestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        $this->tempFiles = [];
        parent::tearDown();
    }

    #[Test]
    public function receivesMultiplePushedResponsesOverH2cWithRealServer(): void
    {
        $server = $this->startHttpServer();
        $served = [];
        $pushHookCalls = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$served): ResponseInterface {
            $method = $request->getMethod();
            $path = $request->getUri()->getPath();
            $served[] = $method . ':' . $path;

            if ($method === 'HEAD') {
                return new Response(200, ['X-Head' => 'yes']);
            }

            return new Response(
                200,
                ['Content-Type' => 'text/plain', 'X-Path' => $path],
                'body:' . $path,
            );
        });
        $server->onPush(static function (ServerRequestInterface $request) use (&$pushHookCalls): iterable {
            $path = $request->getUri()->getPath();
            $pushHookCalls[] = $path;

            if ($path !== '/index') {
                return [];
            }

            return [
                new PushRequest('/style.css?v=1', 'GET', ['X-Push' => 'yes']),
                new PushRequest('/empty.txt', 'HEAD'),
            ];
        });

        $pushed = [];
        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));
        $client->onPush(static function (RequestInterface $request, ResponseInterface $response) use (&$pushed): void {
            $pushed[$request->getUri()->getPath()] = ['request' => $request, 'response' => $response];
        });
        $base = 'http://127.0.0.1:' . $server->getPort();
        $main = $client->sendRequest(new Request('GET', $base . '/index?x=1'));

        self::assertSame(200, $main->getStatusCode());
        self::assertSame('2.0', $main->getProtocolVersion());
        self::assertSame('body:/index', (string) $main->getBody());

        $this->waitUntil(static function () use (&$pushed): bool {
            return count($pushed) === 2;
        });

        self::assertSame(['/index'], $pushHookCalls);
        self::assertArrayHasKey('/style.css', $pushed);
        self::assertArrayHasKey('/empty.txt', $pushed);

        $assetRequest = $pushed['/style.css']['request'];
        $assetResponse = $pushed['/style.css']['response'];
        self::assertInstanceOf(RequestInterface::class, $assetRequest);
        self::assertInstanceOf(ResponseInterface::class, $assetResponse);
        self::assertSame('GET', $assetRequest->getMethod());
        self::assertSame('2.0', $assetRequest->getProtocolVersion());
        self::assertSame('http', $assetRequest->getUri()->getScheme());
        self::assertSame('127.0.0.1', $assetRequest->getUri()->getHost());
        self::assertSame($server->getPort(), $assetRequest->getUri()->getPort());
        self::assertSame('/style.css', $assetRequest->getUri()->getPath());
        self::assertSame('v=1', $assetRequest->getUri()->getQuery());
        self::assertSame('yes', $assetRequest->getHeaderLine('X-Push'));
        self::assertSame(200, $assetResponse->getStatusCode());
        self::assertSame('OK', $assetResponse->getReasonPhrase());
        self::assertSame('2.0', $assetResponse->getProtocolVersion());
        self::assertSame('text/plain', $assetResponse->getHeaderLine('Content-Type'));
        self::assertSame('/style.css', $assetResponse->getHeaderLine('X-Path'));
        self::assertSame('body:/style.css', (string) $assetResponse->getBody());

        $headRequest = $pushed['/empty.txt']['request'];
        $headResponse = $pushed['/empty.txt']['response'];
        self::assertSame('HEAD', $headRequest->getMethod());
        self::assertSame('2.0', $headRequest->getProtocolVersion());
        self::assertSame(200, $headResponse->getStatusCode());
        self::assertSame('2.0', $headResponse->getProtocolVersion());
        self::assertSame('yes', $headResponse->getHeaderLine('X-Head'));
        self::assertSame('', (string) $headResponse->getBody());

        self::assertContains('GET:/index', $served);
        self::assertContains('GET:/style.css', $served);
        self::assertContains('HEAD:/empty.txt', $served);
    }

    #[Test]
    public function pushIsDisabledByDefaultAndServerNeverInvokesPushHook(): void
    {
        $server = $this->startHttpServer();
        $pushHookCalls = 0;
        $server->setHandler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['X-Path' => $request->getUri()->getPath()],
            'body:' . $request->getUri()->getPath(),
        ));
        $server->setPushHandler(static function () use (&$pushHookCalls): iterable {
            $pushHookCalls++;

            return [new PushRequest('/pushed')];
        });

        $clientPushes = 0;
        $client = $this->createClient(new HttpClientOptions(h2c: true));
        $client->setPushHandler(static function () use (&$clientPushes): void {
            $clientPushes++;
        });
        $response = $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/main'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('2.0', $response->getProtocolVersion());
        self::assertSame('body:/main', (string) $response->getBody());

        $this->inCoroutine(static function (): void {
            delay(0.05);
        });

        self::assertSame(0, $pushHookCalls);
        self::assertSame(0, $clientPushes);
    }

    #[Test]
    public function acceptsAndDiscardsPushWhenHandlerIsNotSet(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendPushPromise($request['streamId'], 2, $this->promiseHeaders($request['authority'], '/asset'));
            $h2->sendResponse(2, 200, [], 'asset-body');
            $h2->sendResponse($request['streamId'], 200, ['X-Main' => 'yes'], 'main-body');
            $h2->readFrame(0.2);
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));
        $response = $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/index'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('main-body', (string) $response->getBody());
    }

    #[Test]
    public function handlesPushPromiseSplitAcrossContinuationFrames(): void
    {
        $largeValue = str_repeat('a', 20000);
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use ($largeValue): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $headers = $this->promiseHeaders($request['authority'], '/large-header', 'GET', [
                'x-big' => $largeValue,
            ]);
            $h2->sendPushPromise($request['streamId'], 2, $headers);
            $h2->sendResponse(2, 200, ['X-Pushed' => 'yes'], 'pushed-body');
            $h2->sendResponse($request['streamId'], 200, [], 'main-body');
            $h2->readFrame(0.2);
        });

        $pushed = [];
        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));
        $client->onPush(static function (RequestInterface $request, ResponseInterface $response) use (&$pushed): void {
            $pushed[] = ['request' => $request, 'response' => $response];
        });
        $response = $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/index'));

        self::assertSame('main-body', (string) $response->getBody());
        $this->waitUntil(static function () use (&$pushed): bool {
            return count($pushed) === 1;
        });
        self::assertSame('/large-header', $pushed[0]['request']->getUri()->getPath());
        self::assertSame($largeValue, $pushed[0]['request']->getHeaderLine('X-Big'));
        self::assertSame('pushed-body', (string) $pushed[0]['response']->getBody());
        self::assertSame('yes', $pushed[0]['response']->getHeaderLine('X-Pushed'));
    }

    #[Test]
    public function handlesLargePushedResponseWithFlowControlWindowUpdates(): void
    {
        $payload = str_repeat('p', 100000);
        $updates = ['connection' => 0, 'stream' => 0];
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use ($payload, &$updates): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $streamId = $request['streamId'];
            $h2->sendPushPromise($streamId, 2, $this->promiseHeaders($request['authority'], '/big'));
            $h2->sendHeaders(2, [
                [':status', '200'],
                ['content-length', (string) strlen($payload)],
            ]);
            $h2->sendResponse($streamId, 200, [], 'main-body');

            $connectionWindow = 65535;
            $streamWindow = 65535;
            $offset = 0;
            $length = strlen($payload);

            while ($offset < $length) {
                $available = min($connectionWindow, $streamWindow, 16384);

                if ($available > 0) {
                    $chunk = substr($payload, $offset, $available);
                    $offset += strlen($chunk);
                    $connectionWindow -= strlen($chunk);
                    $streamWindow -= strlen($chunk);
                    $h2->sendData(2, $chunk, $offset >= $length);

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

                    if ($info['streamId'] === 0) {
                        $connectionWindow += $info['increment'];
                        $updates['connection']++;
                    } elseif ($info['streamId'] === 2) {
                        $streamWindow += $info['increment'];
                        $updates['stream']++;
                    }
                }
            }

            $h2->readFrame(1.0);
        });

        $pushedBody = null;
        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));
        $client->onPush(static function (RequestInterface $request, ResponseInterface $response) use (&$pushedBody): void {
            $pushedBody = (string) $response->getBody();
        });
        $response = $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/index'));

        self::assertSame('main-body', (string) $response->getBody());
        $this->waitUntil(static function () use (&$pushedBody): bool {
            return $pushedBody !== null;
        });
        self::assertSame($payload, $pushedBody);
        self::assertGreaterThan(0, $updates['connection']);
        self::assertGreaterThan(0, $updates['stream']);
    }

    #[Test]
    public function pushPromiseWithDisabledOptionIsProtocolError(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendPushPromise($request['streamId'], 2, $this->promiseHeaders($request['authority'], '/asset'));
            $h2->readFrame(0.5);
        });

        $clientPushes = 0;
        $client = $this->createClient(new HttpClientOptions(h2c: true));
        $client->setPushHandler(static function () use (&$clientPushes): void {
            $clientPushes++;
        });

        try {
            $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/index'));
            self::fail('Expected HttpClientException');
        } catch (HttpClientException $error) {
            self::assertStringContainsString('push is disabled', $error->getMessage());
        }

        self::assertSame(0, $clientPushes);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function invalidPromisedStreamIds(): iterable
    {
        yield 'zero' => [0];
        yield 'odd' => [3];
        yield 'odd high' => [7];
    }

    #[Test]
    #[DataProvider('invalidPromisedStreamIds')]
    public function rejectsInvalidPromisedStreamId(int $promisedId): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use ($promisedId): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendRawPushPromise(
                $request['streamId'],
                $promisedId,
                $this->promiseHeaders($request['authority'], '/asset'),
            );
            $h2->readFrame(0.5);
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));

        $this->expectException(HttpClientException::class);
        $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/index'));
    }

    #[Test]
    public function excessConcurrentPushPromisesAreRefusedWithoutBreakingMainResponse(): void
    {
        $refused = [];
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$refused): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            for ($index = 0; $index < 20; $index++) {
                $h2->sendPushPromise(
                    $request['streamId'],
                    2 + $index * 2,
                    $this->promiseHeaders($request['authority'], '/asset-' . $index),
                );
            }

            $h2->sendResponse($request['streamId'], 200, [], 'main-body');

            while (true) {
                $frame = $h2->readFrame(0.5);

                if ($frame === null) {
                    break;
                }

                if ($frame->is(FrameType::RST_STREAM)) {
                    $refused[] = $frame->streamId;
                }
            }
        });

        $pushes = 0;
        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));
        $client->onPush(static function () use (&$pushes): void {
            $pushes++;
        });
        $response = $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/index'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('main-body', (string) $response->getBody());
        $this->waitUntil(static function () use (&$refused): bool {
            return count($refused) === 4;
        });
        self::assertSame([34, 36, 38, 40], $refused);
        self::assertSame(0, $pushes);
    }

    #[Test]
    public function rejectsDuplicatePromisedStreamId(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $headers = $this->promiseHeaders($request['authority'], '/asset');
            $h2->sendPushPromise($request['streamId'], 2, $headers);
            $h2->sendPushPromise($request['streamId'], 2, $headers);
            $h2->readFrame(0.5);
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));

        $this->expectException(HttpClientException::class);
        $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/index'));
    }

    #[Test]
    public function rejectsDecreasingPromisedStreamId(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendPushPromise(
                $request['streamId'],
                4,
                $this->promiseHeaders($request['authority'], '/first'),
            );
            $h2->sendPushPromise(
                $request['streamId'],
                2,
                $this->promiseHeaders($request['authority'], '/second'),
            );
            $h2->readFrame(0.5);
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));

        $this->expectException(HttpClientException::class);
        $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/index'));
    }

    #[Test]
    public function rejectsPushPromiseOnUnknownParentStream(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendPushPromise(3, 2, $this->promiseHeaders($request['authority'], '/asset'));
            $h2->readFrame(0.5);
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));

        $this->expectException(HttpClientException::class);
        $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/index'));
    }

    #[Test]
    public function rejectsPushPromiseOnClosedParentStream(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            while (($request = $h2->readRequest(2.0)) !== null) {
                if ($request['streamId'] === 1) {
                    $h2->sendResponse(1, 200, [], 'first');

                    continue;
                }

                $h2->sendPushPromise(1, 2, $this->promiseHeaders($request['authority'], '/asset'));
                $h2->readFrame(0.5);

                return;
            }
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));
        $base = 'http://127.0.0.1:' . $server->getPort();
        $first = $client->sendRequest(new Request('GET', $base . '/first'));
        self::assertSame('first', (string) $first->getBody());

        $this->expectException(HttpClientException::class);
        $client->sendRequest(new Request('GET', $base . '/second'));
    }

    #[Test]
    public function rejectsHeadersOnUnpromisedEvenStream(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendHeaders(2, [[':status', '200']], true);
            $h2->readFrame(0.5);
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));

        $this->expectException(HttpClientException::class);
        $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/index'));
    }

    #[Test]
    public function rejectsDataOnUnpromisedEvenStream(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendData(2, 'bad-data', true);
            $h2->readFrame(0.5);
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));

        $this->expectException(HttpClientException::class);
        $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/index'));
    }

    #[Test]
    public function rstStreamOnPromisedStreamCancelsPushWithoutBreakingConnection(): void
    {
        $connections = 0;
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$connections): void {
            $connections++;

            while (($request = $h2->readRequest(2.0)) !== null) {
                if ($request['path'] === '/one') {
                    $h2->sendPushPromise(
                        $request['streamId'],
                        2,
                        $this->promiseHeaders($request['authority'], '/cancelled'),
                    );
                    $h2->sendRstStream(2, ErrorCode::CANCEL);
                    $h2->sendResponse($request['streamId'], 200, [], 'one');

                    continue;
                }

                $h2->sendResponse($request['streamId'], 200, [], 'two');
            }
        });

        $pushed = 0;
        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));
        $client->setPushHandler(static function () use (&$pushed): void {
            $pushed++;
        });
        $base = 'http://127.0.0.1:' . $server->getPort();

        $first = $client->sendRequest(new Request('GET', $base . '/one'));
        self::assertSame('one', (string) $first->getBody());
        $second = $client->sendRequest(new Request('GET', $base . '/two'));
        self::assertSame('two', (string) $second->getBody());
        self::assertSame(1, $connections);
        self::assertSame(0, $pushed);
    }

    #[Test]
    public function goAwayWithActivePushCancelsPushAndClosesConnectionWhenDone(): void
    {
        $closed = false;
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$closed): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $streamId = $request['streamId'];
            $h2->sendPushPromise($streamId, 2, $this->promiseHeaders($request['authority'], '/never'));
            $h2->sendResponse($streamId, 200, [], 'main-body');
            $h2->sendGoAway($streamId, ErrorCode::NO_ERROR);

            $started = hrtime(true);

            while ($h2->readFrame(1.0) !== null) {
            }

            $closed = (hrtime(true) - $started) / 1_000_000_000 < 0.5;
        });

        $pushed = 0;
        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));
        $client->setPushHandler(static function () use (&$pushed): void {
            $pushed++;
        });
        $response = $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/index'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('main-body', (string) $response->getBody());
        $this->waitUntil(static function () use (&$closed): bool {
            return $closed;
        });
        self::assertSame(0, $pushed);
    }

    #[Test]
    public function connectionCloseWithActivePushFailsMainRequestWithoutHanging(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendPushPromise($request['streamId'], 2, $this->promiseHeaders($request['authority'], '/never'));
            $h2->sendHeaders(2, [[':status', '200']]);
        });

        $pushed = 0;
        $client = $this->createClient(new HttpClientOptions(
            h2c: true,
            http2Push: true,
            requestTimeout: 2.0,
        ));
        $client->setPushHandler(static function () use (&$pushed): void {
            $pushed++;
        });

        try {
            $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/index'));
            self::fail('Expected NetworkException');
        } catch (NetworkException $error) {
            self::assertStringContainsString('closed', $error->getMessage());
        }

        self::assertSame(0, $pushed);
    }

    #[Test]
    public function handlerExceptionDoesNotBreakConnectionOrSubsequentRequests(): void
    {
        $connections = 0;
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$connections): void {
            $connections++;

            while (($request = $h2->readRequest(2.0)) !== null) {
                if ($request['path'] === '/one') {
                    $h2->sendPushPromise(
                        $request['streamId'],
                        2,
                        $this->promiseHeaders($request['authority'], '/asset'),
                    );
                    $h2->sendResponse(2, 200, [], 'asset-body');
                    $h2->sendResponse($request['streamId'], 200, [], 'one');

                    continue;
                }

                $h2->sendResponse($request['streamId'], 200, [], 'two');
            }
        });

        $calls = 0;
        $base = 'http://127.0.0.1:' . $server->getPort();
        $log = $this->captureErrorLog(function () use ($base, &$calls, &$connections): void {
            $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));
            $client->setPushHandler(static function () use (&$calls): void {
                $calls++;

                throw new \RuntimeException('handler failure');
            });

            $first = $client->sendRequest(new Request('GET', $base . '/one'));
            self::assertSame('one', (string) $first->getBody());
            $this->waitUntil(static function () use (&$calls): bool {
                return $calls === 1;
            });

            $second = $client->sendRequest(new Request('GET', $base . '/two'));
            self::assertSame('two', (string) $second->getBody());
            self::assertSame(1, $connections);
            self::assertSame(1, $calls);
        });

        self::assertStringContainsString('HTTP/2 push handler failed', $log);
        self::assertStringContainsString('handler failure', $log);
    }

    #[Test]
    public function brokenPushedCompressedResponseIsLoggedAndSkippedWithoutBreakingConnection(): void
    {
        $connections = 0;
        $server = $this->startHttp2Server(function (Http2TestConnection $h2) use (&$connections): void {
            $connections++;

            while (($request = $h2->readRequest(2.0)) !== null) {
                if ($request['path'] === '/one') {
                    $h2->sendPushPromise(
                        $request['streamId'],
                        2,
                        $this->promiseHeaders($request['authority'], '/broken'),
                    );
                    $h2->sendHeaders(2, [
                        [':status', '200'],
                        ['content-encoding', 'gzip'],
                        ['content-length', '4'],
                    ]);
                    $h2->sendData(2, 'nope', true);
                    $h2->sendResponse($request['streamId'], 200, [], 'one');

                    continue;
                }

                $h2->sendResponse($request['streamId'], 200, [], 'two');
            }
        });
        $calls = 0;
        $base = 'http://127.0.0.1:' . $server->getPort();
        $log = $this->captureErrorLog(function (string $logFile) use ($base, &$calls, &$connections): void {
            $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));
            $client->setPushHandler(static function () use (&$calls): void {
                $calls++;
            });

            $first = $client->sendRequest(new Request('GET', $base . '/one'));
            self::assertSame('one', (string) $first->getBody());
            $this->waitUntil(static function () use ($logFile): bool {
                return is_file($logFile)
                    && str_contains((string) file_get_contents($logFile), 'pushed response decompression failed');
            });

            $second = $client->sendRequest(new Request('GET', $base . '/two'));
            self::assertSame('two', (string) $second->getBody());
            self::assertSame(1, $connections);
            self::assertSame(0, $calls);
        });

        self::assertStringContainsString('HTTP/2 pushed response decompression failed', $log);
        self::assertStringContainsString('Failed to decompress response body', $log);
    }

    #[Test]
    public function pushedNoBodyAndEmptyEncodedResponsesPreserveHeaders(): void
    {
        $server = $this->startHttp2Server(function (Http2TestConnection $h2): void {
            $request = $h2->readRequest(2.0);

            if ($request === null) {
                return;
            }

            $h2->sendPushPromise(
                $request['streamId'],
                2,
                $this->promiseHeaders($request['authority'], '/empty-head', 'HEAD'),
            );
            $h2->sendPushPromise(
                $request['streamId'],
                4,
                $this->promiseHeaders($request['authority'], '/empty-get'),
            );
            $h2->sendHeaders(2, [
                [':status', '200'],
                ['content-encoding', 'gzip'],
                ['content-length', '555'],
            ], true);
            $h2->sendHeaders(4, [
                [':status', '200'],
                ['content-encoding', 'br'],
                ['content-length', '0'],
            ], true);
            $h2->sendResponse($request['streamId'], 200, [], 'main-body');
            $h2->readFrame(0.2);
        });

        $pushed = [];
        $client = $this->createClient(new HttpClientOptions(
            h2c: true,
            http2Push: true,
            responseBufferThreshold: 0,
        ));
        $client->onPush(static function (RequestInterface $request, ResponseInterface $response) use (&$pushed): void {
            $pushed[$request->getUri()->getPath()] = $response;
        });
        $response = $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $server->getPort() . '/index'));

        self::assertSame('main-body', (string) $response->getBody());
        $this->waitUntil(static function () use (&$pushed): bool {
            return count($pushed) === 2;
        });
        self::assertSame(200, $pushed['/empty-head']->getStatusCode());
        self::assertSame('gzip', $pushed['/empty-head']->getHeaderLine('Content-Encoding'));
        self::assertSame('555', $pushed['/empty-head']->getHeaderLine('Content-Length'));
        self::assertSame('', (string) $pushed['/empty-head']->getBody());
        self::assertSame(200, $pushed['/empty-get']->getStatusCode());
        self::assertSame('br', $pushed['/empty-get']->getHeaderLine('Content-Encoding'));
        self::assertSame('0', $pushed['/empty-get']->getHeaderLine('Content-Length'));
        self::assertSame('', (string) $pushed['/empty-get']->getBody());
    }

    #[Test]
    public function realServerPushWithExceptionHandlerKeepsConnectionUsable(): void
    {
        $connections = 0;
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request) use (&$connections): ResponseInterface {
            $path = $request->getUri()->getPath();

            if ($path === '/index') {
                $connections++;
            }

            return new Response(200, [], 'body:' . $path);
        });
        $server->onPush(static function (ServerRequestInterface $request): iterable {
            if ($request->getUri()->getPath() !== '/index') {
                return [];
            }

            return [new PushRequest('/asset')];
        });

        $calls = 0;
        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));
        $client->onPush(static function () use (&$calls): void {
            $calls++;

            throw new \RuntimeException('client push handler failure');
        });
        $base = 'http://127.0.0.1:' . $server->getPort();

        $first = $client->sendRequest(new Request('GET', $base . '/index'));
        self::assertSame('body:/index', (string) $first->getBody());
        $this->waitUntil(static function () use (&$calls): bool {
            return $calls === 1;
        });

        $second = $client->sendRequest(new Request('GET', $base . '/index'));
        self::assertSame('body:/index', (string) $second->getBody());
        $this->waitUntil(static function () use (&$calls): bool {
            return $calls === 2;
        });
        self::assertSame(2, $calls);
    }

    #[Test]
    public function dispatchesPushAfterH2cUpgrade(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['X-Path' => $request->getUri()->getPath()],
            'main:' . $request->getUri()->getPath(),
        ));
        $server->setPushHandler(static function (ServerRequestInterface $request): iterable {
            if ($request->getUri()->getPath() !== '/index') {
                return [];
            }

            return [new PushRequest('/asset.txt', 'GET', ['X-Push' => 'upgrade'])];
        });

        $pushed = [];
        $client = $this->createClient(new HttpClientOptions(h2cUpgrade: true, http2Push: true));
        $client->onPush(static function (RequestInterface $request, ResponseInterface $response) use (&$pushed): void {
            $pushed[] = ['request' => $request, 'response' => $response];
        });
        $response = $client->sendRequest(new Request('GET', $this->serverUrl($server) . '/index'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('2.0', $response->getProtocolVersion());
        self::assertSame('main:/index', (string) $response->getBody());
        $this->waitUntil(static function () use (&$pushed): bool {
            return count($pushed) === 1;
        });
        self::assertSame('/asset.txt', $pushed[0]['request']->getUri()->getPath());
        self::assertSame('2.0', $pushed[0]['request']->getProtocolVersion());
        self::assertSame('upgrade', $pushed[0]['request']->getHeaderLine('X-Push'));
        self::assertSame('2.0', $pushed[0]['response']->getProtocolVersion());
        self::assertSame('main:/asset.txt', (string) $pushed[0]['response']->getBody());
    }

    #[Test]
    public function dispatchesPushOverTlsAlpnH2(): void
    {
        [$certFile, $keyFile] = $this->createSelfSignedCertificate();
        $server = $this->startHttpServer(
            null,
            new ServerOptions(tls: new TlsOptions(
                localCert: $certFile,
                localKey: $keyFile,
                alpnProtocols: ['h2', 'http/1.1'],
            )),
        );
        $server->setHandler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['X-Path' => $request->getUri()->getPath()],
            'secure:' . $request->getUri()->getPath(),
        ));
        $server->onPush(static function (ServerRequestInterface $request): iterable {
            if ($request->getUri()->getPath() !== '/index') {
                return [];
            }

            return [new PushRequest('/asset.js')];
        });

        $pushed = [];
        $client = $this->createClient(new HttpClientOptions(
            http2Push: true,
            connectTimeout: 2.0,
            requestTimeout: 3.0,
            verifyPeer: false,
            verifyPeerName: false,
            allowSelfSigned: true,
        ));
        $client->onPush(static function (RequestInterface $request, ResponseInterface $response) use (&$pushed): void {
            $pushed[] = ['request' => $request, 'response' => $response];
        });
        $response = $client->sendRequest(new Request(
            'GET',
            'https://127.0.0.1:' . $server->getPort() . '/index',
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('2.0', $response->getProtocolVersion());
        self::assertSame('secure:/index', (string) $response->getBody());
        $this->waitUntil(static function () use (&$pushed): bool {
            return count($pushed) === 1;
        });
        $request = $pushed[0]['request'];
        $response = $pushed[0]['response'];
        self::assertSame('https', $request->getUri()->getScheme());
        self::assertSame('127.0.0.1', $request->getUri()->getHost());
        self::assertSame($server->getPort(), $request->getUri()->getPort());
        self::assertSame('/asset.js', $request->getUri()->getPath());
        self::assertSame('2.0', $request->getProtocolVersion());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('2.0', $response->getProtocolVersion());
        self::assertSame('secure:/asset.js', (string) $response->getBody());
    }

    #[Test]
    public function dispatchesPushWithConcurrentMainRequests(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['X-Path' => $request->getUri()->getPath()],
            'main:' . $request->getUri()->getPath(),
        ));
        $server->setPushHandler(static function (ServerRequestInterface $request): iterable {
            $path = $request->getUri()->getPath();

            if ($path === '/one') {
                return [new PushRequest('/asset-one')];
            }

            if ($path === '/two') {
                return [new PushRequest('/asset-two')];
            }

            return [];
        });

        $pushed = [];
        $client = $this->createClient(new HttpClientOptions(h2c: true, http2Push: true));
        $client->onPush(static function (RequestInterface $request, ResponseInterface $response) use (&$pushed): void {
            $pushed[$request->getUri()->getPath()] = (string) $response->getBody();
        });
        $base = 'http://127.0.0.1:' . $server->getPort();

        $responses = $this->inCoroutine(static function () use ($client, $base): array {
            $futures = [
                '/one' => async(static fn (): string => (string) $client->sendRequest(
                    new Request('GET', $base . '/one'),
                )->getBody()),
                '/two' => async(static fn (): string => (string) $client->sendRequest(
                    new Request('GET', $base . '/two'),
                )->getBody()),
            ];

            return await(Future::all($futures));
        });

        self::assertSame(['/one' => 'main:/one', '/two' => 'main:/two'], $responses);
        $this->waitUntil(static function () use (&$pushed): bool {
            return count($pushed) === 2;
        });
        self::assertSame('main:/asset-one', $pushed['/asset-one'] ?? null);
        self::assertSame('main:/asset-two', $pushed['/asset-two'] ?? null);
    }

    private function captureErrorLog(callable $callback): string
    {
        $logFile = tempnam(sys_get_temp_dir(), 'http2-push-log-');

        if ($logFile === false) {
            self::fail('Unable to create temporary error log file');
        }

        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);

        try {
            $callback($logFile);

            return is_file($logFile) ? (string) file_get_contents($logFile) : '';
        } finally {
            if ($previous === false || $previous === '') {
                ini_set('error_log', '');
            } else {
                ini_set('error_log', $previous);
            }

            if (is_file($logFile)) {
                unlink($logFile);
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

    /**
     * @return array{string, string}
     */
    private function createSelfSignedCertificate(): array
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        if ($key === false) {
            self::fail('Failed to generate private key');
        }

        $csr = openssl_csr_new(['commonName' => '127.0.0.1'], $key, ['digest_alg' => 'sha256']);

        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            self::fail('Failed to generate CSR');
        }

        $certificate = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);

        if ($certificate === false) {
            self::fail('Failed to sign certificate');
        }

        $certPem = '';
        $keyPem = '';

        if (!openssl_x509_export($certificate, $certPem) || !openssl_pkey_export($key, $keyPem)) {
            self::fail('Failed to export certificate or key');
        }

        $base = sys_get_temp_dir() . '/renesans-push-' . bin2hex(random_bytes(8));
        $certFile = $base . '.crt';
        $keyFile = $base . '.key';

        if (file_put_contents($certFile, $certPem) === false || file_put_contents($keyFile, $keyPem) === false) {
            self::fail('Failed to write certificate files');
        }

        $this->tempFiles[] = $certFile;
        $this->tempFiles[] = $keyFile;

        return [$certFile, $keyFile];
    }
}
