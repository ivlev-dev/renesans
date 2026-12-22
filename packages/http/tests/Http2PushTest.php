<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;
use Renesans\Http\PushRequest;
use Renesans\Http\StreamingBody;
use Renesans\Http\Tests\Support\Http2TestClient;
use Renesans\Http2\ConnectionPreface;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameType;
use Renesans\Http2\GoAway;
use Renesans\Http2\Settings;

use function Renesans\Coroutine\delay;

require_once __DIR__ . '/HttpTestCase.php';
require_once __DIR__ . '/Support/Http2Response.php';
require_once __DIR__ . '/Support/Http2TestClient.php';

final class Http2PushTest extends HttpTestCase
{
    private function connectClient(HttpServer $server): Http2TestClient
    {
        $transport = $this->connect($server->getAddress());

        return new Http2TestClient($transport, $server->getHost() . ':' . $server->getPort());
    }

    private static function pushRequest(string $path, string $method = 'GET', mixed $headers = []): PushRequest
    {
        return new PushRequest($path, $method, $headers);
    }

    /**
     * @return iterable<PushRequest>
     */
    private static function invalidPushIterable(mixed $result): iterable
    {
        return $result;
    }

    private function assertInvalidPushRequest(callable $factory): void
    {
        try {
            $factory();
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function pushPromiseAndPushedResponseAreDeliveredWithHpackHeaders(): void
    {
        $server = $this->startHttpServer();
        $handlerLog = [];
        $pushHandlerLog = [];
        $server->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
            return $next->handle($request)->withHeader('X-Middleware', 'yes');
        });
        $server->setHandler(static function (ServerRequestInterface $request) use (&$handlerLog): ResponseInterface {
            $path = $request->getUri()->getPath();
            $query = $request->getUri()->getQuery();
            $handlerLog[] = [
                'method' => $request->getMethod(),
                'path' => $path,
                'query' => $query,
                'protocol' => $request->getProtocolVersion(),
                'headers' => $request->getHeaders(),
            ];

            return new Response(
                200,
                ['Content-Type' => 'text/plain'],
                $request->getMethod() . ':' . $path . ($query !== '' ? '?' . $query : ''),
            );
        });
        $server->setPushHandler(static function (ServerRequestInterface $request) use (&$pushHandlerLog): iterable {
            $path = $request->getUri()->getPath();
            $pushHandlerLog[] = $path;

            if ($path !== '/index') {
                return [];
            }

            return [new PushRequest('/style.css?v=1', 'GET', [
                'X-Push' => 'yes',
                'accept' => 'text/css',
                'host' => 'ignored.example',
                'connection' => 'close',
                'x-multi' => ['a', 'b'],
            ])];
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open(true, (new Settings(enablePush: true))->toFrame());
            $mainId = $client->nextStreamId();
            $client->sendRequest($mainId, 'GET', '/index');
            $promises = $client->waitForPushPromises(1);

            $this->assertArrayHasKey(2, $promises);
            $promise = $promises[2];
            $this->assertSame($mainId, $promise['parentStreamId']);
            $this->assertSame('GET', $promise['pseudo'][':method']);
            $this->assertSame('http', $promise['pseudo'][':scheme']);
            $this->assertSame($server->getHost() . ':' . $server->getPort(), $promise['pseudo'][':authority']);
            $this->assertSame('/style.css?v=1', $promise['pseudo'][':path']);
            $this->assertSame(['yes'], $promise['headers']['x-push'] ?? null);
            $this->assertSame(['text/css'], $promise['headers']['accept'] ?? null);
            $this->assertSame(['a', 'b'], $promise['headers']['x-multi'] ?? null);
            $this->assertArrayNotHasKey('host', $promise['headers']);
            $this->assertArrayNotHasKey('connection', $promise['headers']);
            $this->assertNotSame(0, $promise['flags'] & Flags::END_HEADERS);
            $this->assertSame(0, $promise['flags'] & Flags::END_STREAM);
            $this->assertSame(0, $promise['continuationCount']);

            $responses = $client->readResponses([$mainId, 2]);
            $this->assertSame(200, $responses[$mainId]->status);
            $this->assertSame('GET:/index', $responses[$mainId]->body);
            $this->assertSame('yes', $responses[$mainId]->getHeader('x-middleware'));
            $this->assertSame(200, $responses[2]->status);
            $this->assertSame('GET:/style.css?v=1', $responses[2]->body);
            $this->assertSame('yes', $responses[2]->getHeader('x-middleware'));
        });

        $this->assertSame(['/index'], $pushHandlerLog);
        $this->assertCount(2, $handlerLog);
        $this->assertSame(['/index', '/style.css'], \array_column($handlerLog, 'path'));
        $this->assertSame(['2.0', '2.0'], \array_column($handlerLog, 'protocol'));
        $this->assertSame('GET', $handlerLog[1]['method']);
    }

    #[Test]
    public function disabledPushSkipsPromiseAndPushedDispatch(): void
    {
        $server = $this->startHttpServer();
        $handlerPaths = [];
        $pushCalls = 0;
        $server->setHandler(static function (ServerRequestInterface $request) use (&$handlerPaths): ResponseInterface {
            $path = $request->getUri()->getPath();
            $handlerPaths[] = $path;

            return new Response(200, [], 'body:' . $path);
        });
        $server->setPushHandler(static function (ServerRequestInterface $request) use (&$pushCalls): iterable {
            $pushCalls++;

            return [new PushRequest('/pushed')];
        });

        $this->inCoroutine(function () use ($server, &$handlerPaths, &$pushCalls): void {
            $client = $this->connectClient($server);
            $client->open(true, (new Settings(enablePush: false))->toFrame());
            $streamId = $client->nextStreamId();
            $client->sendRequest($streamId, 'GET', '/main');
            $response = $client->readResponse($streamId);

            $this->assertSame(200, $response->status);
            $this->assertSame('body:/main', $response->body);
            $this->assertSame([], $client->getPushPromises());
            $this->assertSame(['/main'], $handlerPaths);
            $this->assertSame(0, $pushCalls);
        });
    }

    #[Test]
    public function settingsUpdateToDisablePushTakesEffect(): void
    {
        $server = $this->startHttpServer();
        $handlerPaths = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$handlerPaths): ResponseInterface {
            $path = $request->getUri()->getPath();
            $handlerPaths[] = $path;

            return new Response(200, [], 'body:' . $path);
        });
        $server->setPushHandler(static function (): iterable {
            return [new PushRequest('/pushed')];
        });

        $this->inCoroutine(function () use ($server, &$handlerPaths): void {
            $client = $this->connectClient($server);
            $client->open();
            $client->sendFrame((new Settings(enablePush: false))->toFrame());

            while (true) {
                $frame = $client->readFrame();

                if ($frame->is(FrameType::SETTINGS) && $frame->hasFlag(Flags::ACK)) {
                    break;
                }

                if ($frame->is(FrameType::SETTINGS) && !$frame->hasFlag(Flags::ACK)) {
                    $client->sendFrame(Frame::settings('', true));
                }
            }

            $streamId = $client->nextStreamId();
            $client->sendRequest($streamId, 'GET', '/main');
            $response = $client->readResponse($streamId);

            $this->assertSame(200, $response->status);
            $this->assertSame('body:/main', $response->body);
            $this->assertSame([], $client->getPushPromises());
            $this->assertSame(['/main'], $handlerPaths);
        });
    }

    #[Test]
    public function multiplePushesGetIncreasingEvenStreamIdsAndMultiplexWithMainResponses(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $path = $request->getUri()->getPath();

            return new Response(200, [], 'body:' . $path);
        });
        $server->setPushHandler(static function (ServerRequestInterface $request): iterable {
            $path = $request->getUri()->getPath();

            if ($path === '/page1') {
                return [new PushRequest('/a'), new PushRequest('/b')];
            }

            if ($path === '/page2') {
                return [new PushRequest('/c')];
            }

            return [];
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open(true, (new Settings(enablePush: true))->toFrame());
            $first = $client->nextStreamId();
            $client->sendRequest($first, 'GET', '/page1');
            $promises = $client->waitForPushPromises(2);
            $this->assertSame([2, 4], \array_keys($promises));
            $this->assertSame($first, $promises[2]['parentStreamId']);
            $this->assertSame($first, $promises[4]['parentStreamId']);
            $this->assertSame('/a', $promises[2]['pseudo'][':path']);
            $this->assertSame('/b', $promises[4]['pseudo'][':path']);

            $second = $client->nextStreamId();
            $client->sendRequest($second, 'GET', '/page2');
            $promises = $client->waitForPushPromises(3);
            $this->assertSame([2, 4, 6], \array_keys($promises));
            $this->assertSame($second, $promises[6]['parentStreamId']);
            $this->assertSame('/c', $promises[6]['pseudo'][':path']);

            $responses = $client->readResponses([$first, $second, 2, 4, 6]);
            $this->assertSame('body:/page1', $responses[$first]->body);
            $this->assertSame('body:/page2', $responses[$second]->body);
            $this->assertSame('body:/a', $responses[2]->body);
            $this->assertSame('body:/b', $responses[4]->body);
            $this->assertSame('body:/c', $responses[6]->body);
        });
    }

    #[Test]
    public function headAndEmptyPushedResponsesSendNoBody(): void
    {
        $server = $this->startHttpServer();
        $events = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$events): ResponseInterface {
            $path = $request->getUri()->getPath();

            if ($path === '/head-body') {
                return new Response(200, ['Content-Length' => '5'], new StreamingBody(static function () use (&$events): \Generator {
                    $events[] = 'head-body-read';
                    yield 'hello';
                }));
            }

            if ($path === '/empty') {
                return new Response(204, [], '');
            }

            return new Response(200, [], 'main');
        });
        $server->setPushHandler(static function (): iterable {
            return [new PushRequest('/head-body', 'HEAD'), new PushRequest('/empty')];
        });

        $this->inCoroutine(function () use ($server, &$events): void {
            $client = $this->connectClient($server);
            $client->open(true, (new Settings(enablePush: true))->toFrame());
            $mainId = $client->nextStreamId();
            $client->sendRequest($mainId, 'GET', '/main');
            $client->waitForPushPromises(2);
            $responses = $client->readResponses([$mainId, 2, 4]);

            $this->assertSame(200, $responses[$mainId]->status);
            $this->assertSame('main', $responses[$mainId]->body);
            $this->assertSame(200, $responses[2]->status);
            $this->assertSame('', $responses[2]->body);
            $this->assertSame('5', $responses[2]->getHeader('content-length'));
            $this->assertSame(204, $responses[4]->status);
            $this->assertSame('', $responses[4]->body);
            $this->assertSame([], $events);
        });
    }

    #[Test]
    public function pushedResponseWaitsForWindowUpdates(): void
    {
        $server = $this->startHttpServer();
        $body = \str_repeat('0123456789', 4);
        $server->setHandler(static function (ServerRequestInterface $request) use ($body): ResponseInterface {
            if ($request->getUri()->getPath() === '/push') {
                return new Response(200, ['Content-Type' => 'text/plain'], $body);
            }

            return new Response(200, [], 'ok');
        });
        $server->setPushHandler(static function (): iterable {
            return [new PushRequest('/push')];
        });

        $this->inCoroutine(function () use ($server, $body): void {
            $client = $this->connectClient($server);
            $client->open(true, (new Settings(initialWindowSize: 16, enablePush: true))->toFrame());
            $mainId = $client->nextStreamId();
            $client->sendRequest($mainId, 'GET', '/main');
            $client->waitForPushPromises(1, false);

            $firstData = null;

            for ($attempt = 0; $attempt < 20; $attempt++) {
                $frame = $client->readTrackedFrame(false);

                if ($frame->is(FrameType::DATA) && $frame->streamId === 2) {
                    $firstData = $frame;
                    break;
                }
            }

            $this->assertNotNull($firstData);
            $this->assertSame(16, \strlen($firstData->payload));
            $this->assertFalse($firstData->hasFlag(Flags::END_STREAM));

            $client->sendWindowUpdate(0, 24);
            $client->sendWindowUpdate(2, 24);
            $responses = $client->readResponses([$mainId, 2]);

            $this->assertSame('ok', $responses[$mainId]->body);
            $this->assertSame(200, $responses[2]->status);
            $this->assertSame($body, $responses[2]->body);
        });
    }

    #[Test]
    public function largePushedResponseExceedsConnectionWindowAndStreamsProgressively(): void
    {
        $server = $this->startHttpServer();
        $largeBody = \str_repeat('x', 100000);
        $events = [];
        $server->setHandler(static function (ServerRequestInterface $request) use ($largeBody, &$events): ResponseInterface {
            $path = $request->getUri()->getPath();

            if ($path === '/large') {
                return new Response(200, [], $largeBody);
            }

            if ($path === '/stream') {
                return new Response(200, [], new StreamingBody(static function () use (&$events): \Generator {
                    $events[] = 'first';
                    yield 'first';
                    delay(0.1);
                    $events[] = 'second';
                    yield 'second';
                }));
            }

            return new Response(200, [], 'main');
        });
        $server->setPushHandler(static function (ServerRequestInterface $request): iterable {
            $path = $request->getUri()->getPath();

            if ($path === '/main-large') {
                return [new PushRequest('/large')];
            }

            if ($path === '/main-stream') {
                return [new PushRequest('/stream')];
            }

            return [];
        });

        $this->inCoroutine(function () use ($server, $largeBody, &$events): void {
            $client = $this->connectClient($server);
            $client->open(true, (new Settings(enablePush: true))->toFrame());
            $mainId = $client->nextStreamId();
            $client->sendRequest($mainId, 'GET', '/main-large');
            $client->waitForPushPromises(1);
            $responses = $client->readResponses([$mainId, 2]);
            $this->assertSame('main', $responses[$mainId]->body);
            $this->assertSame(200, $responses[2]->status);
            $this->assertSame(\strlen($largeBody), \strlen($responses[2]->body));
            $this->assertSame($largeBody, $responses[2]->body);

            $streamMain = $client->nextStreamId();
            $client->sendRequest($streamMain, 'GET', '/main-stream');
            $client->waitForPushPromises(2);
            $this->assertArrayHasKey(4, $client->getPushPromises());
            $firstChunk = null;

            for ($attempt = 0; $attempt < 20; $attempt++) {
                $frame = $client->readTrackedFrame(true);

                if ($frame->is(FrameType::DATA) && $frame->streamId === 4) {
                    $firstChunk = $frame;
                    break;
                }
            }

            $this->assertNotNull($firstChunk);
            $this->assertSame('first', $firstChunk->payload);
            $this->assertFalse($firstChunk->hasFlag(Flags::END_STREAM));
            $this->assertSame(['first'], $events);

            $responses = $client->readResponses([$streamMain, 4]);
            $this->assertSame('main', $responses[$streamMain]->body);
            $this->assertSame('firstsecond', $responses[4]->body);
            $this->assertSame(['first', 'second'], $events);
        });
    }

    #[Test]
    public function largePushHeadersAreSplitAcrossPushPromiseAndContinuation(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (): ResponseInterface {
            return new Response(200, [], 'main');
        });
        $server->setPushHandler(static function (): iterable {
            return [new PushRequest('/big', 'GET', ['x-big' => \str_repeat('a', 50000)])];
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open(true, (new Settings(enablePush: true))->toFrame());
            $mainId = $client->nextStreamId();
            $client->sendRequest($mainId, 'GET', '/main');
            $promises = $client->waitForPushPromises(1);
            $this->assertArrayHasKey(2, $promises);
            $promise = $promises[2];
            $this->assertSame(0, $promise['flags'] & Flags::END_STREAM);
            $this->assertSame(0, $promise['flags'] & Flags::END_HEADERS);
            $this->assertGreaterThan(0, $promise['continuationCount']);
            $this->assertSame('/big', $promise['pseudo'][':path']);
            $this->assertSame(\str_repeat('a', 50000), $promise['headers']['x-big'][0] ?? null);

            $responses = $client->readResponses([$mainId, 2]);
            $this->assertSame('main', $responses[$mainId]->body);
            $this->assertSame(200, $responses[2]->status);
        });
    }

    #[Test]
    public function resetOfPromisedStreamDoesNotBreakConnection(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $path = $request->getUri()->getPath();

            if ($path === '/cancel') {
                return new Response(200, [], new StreamingBody(static function (): \Generator {
                    yield 'partial';
                    delay(0.05);
                    yield 'late';
                }));
            }

            return new Response(200, [], 'body:' . $path);
        });
        $server->setPushHandler(static function (ServerRequestInterface $request): iterable {
            if ($request->getUri()->getPath() === '/main') {
                return [new PushRequest('/cancel')];
            }

            return [];
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open(true, (new Settings(enablePush: true))->toFrame());
            $mainId = $client->nextStreamId();
            $client->sendRequest($mainId, 'GET', '/main');
            $client->waitForPushPromises(1);
            $client->sendRstStream(2, ErrorCode::CANCEL);
            $main = $client->readResponse($mainId);
            $this->assertSame(200, $main->status);
            $this->assertSame('body:/main', $main->body);

            $afterId = $client->nextStreamId();
            $client->sendRequest($afterId, 'GET', '/after');
            $after = $client->readResponse($afterId);
            $this->assertSame(200, $after->status);
            $this->assertSame('body:/after', $after->body);
            delay(0.08);
        });
    }

    #[Test]
    public function clientGoAwayAllowsActiveStreamsToFinishAndClosesConnection(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            if ($request->getUri()->getPath() === '/push') {
                return new Response(200, [], new StreamingBody(static function (): \Generator {
                    yield 'a';
                    delay(0.03);
                    yield 'b';
                }));
            }

            return new Response(200, [], 'main');
        });
        $server->setPushHandler(static function (): iterable {
            return [new PushRequest('/push')];
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open(true, (new Settings(enablePush: true))->toFrame());
            $mainId = $client->nextStreamId();
            $client->sendRequest($mainId, 'GET', '/main');
            $client->waitForPushPromises(1);
            $client->sendFrame(GoAway::encode(0, ErrorCode::NO_ERROR));

            $responses = $client->readResponses([$mainId, 2], false);
            $this->assertSame('main', $responses[$mainId]->body);
            $this->assertSame('ab', $responses[2]->body);
            $this->assertSame('', $client->getTransport()->readUntilEof());
        });

        $this->waitFor(static fn (): bool => $server->getConnectionCount() === 0);
    }

    #[Test]
    public function pushedDispatchErrorProduces500Response(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            if ($request->getUri()->getPath() === '/fail') {
                throw new \RuntimeException('pushed handler failed');
            }

            return new Response(200, [], 'main');
        });
        $server->setPushHandler(static function (): iterable {
            return [new PushRequest('/fail')];
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open(true, (new Settings(enablePush: true))->toFrame());
            $mainId = $client->nextStreamId();
            $client->sendRequest($mainId, 'GET', '/main');
            $client->waitForPushPromises(1);
            $responses = $client->readResponses([$mainId, 2]);
            $this->assertSame(200, $responses[$mainId]->status);
            $this->assertSame('main', $responses[$mainId]->body);
            $this->assertSame(500, $responses[2]->status);
            $this->assertSame('Internal Server Error', $responses[2]->body);
        });
    }

    #[Test]
    public function pushHandlerExceptionsAndInvalidPushRequestsDoNotBreakMainRequest(): void
    {
        $this->assertInvalidPushRequest(static fn (): PushRequest => new PushRequest('relative'));
        $this->assertInvalidPushRequest(static fn (): PushRequest => new PushRequest(''));
        $this->assertInvalidPushRequest(static fn (): PushRequest => new PushRequest('/bad path'));
        $this->assertInvalidPushRequest(static fn (): PushRequest => new PushRequest('/bad#fragment'));
        $this->assertInvalidPushRequest(static fn (): PushRequest => new PushRequest('/ok', 'POST'));
        $this->assertInvalidPushRequest(static fn (): PushRequest => new PushRequest('/ok', 'DELETE'));
        $this->assertInvalidPushRequest(static fn (): PushRequest => new PushRequest('/ok', 'GET', ['bad name' => 'x']));
        $this->assertInvalidPushRequest(static fn (): PushRequest => new PushRequest('/ok', 'GET', ['x:y' => 'x']));
        $this->assertInvalidPushRequest(static fn (): PushRequest => new PushRequest('/ok', 'GET', ['x-test' => "a\r\nb"]));
        $this->assertInvalidPushRequest(static fn (): PushRequest => self::pushRequest('/ok', 'GET', ['x-test' => 123]));
        $this->assertInvalidPushRequest(static fn (): PushRequest => self::pushRequest('/ok', 'GET', ['x-test' => [123]]));

        $valid = new PushRequest('/ok?x=1', 'head', ['X-Test' => '1']);
        $this->assertSame('/ok?x=1', $valid->path);
        $this->assertSame('HEAD', $valid->method);
        $this->assertSame(['x-test' => ['1']], $valid->headers);

        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            return new Response(200, [], 'body:' . $request->getUri()->getPath());
        });
        $server->setPushHandler(static function (ServerRequestInterface $request): iterable {
            $path = $request->getUri()->getPath();

            if ($path === '/handler-throws') {
                throw new \RuntimeException('push handler failed');
            }

            if ($path === '/invalid-push-request') {
                return self::invalidPushIterable([new PushRequest('/x', 'POST')]);
            }

            if ($path === '/invalid-result') {
                return self::invalidPushIterable(['not-a-push-request']);
            }

            return [];
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connectClient($server);
            $client->open(true, (new Settings(enablePush: true))->toFrame());

            foreach (['/handler-throws', '/invalid-push-request', '/invalid-result'] as $path) {
                $streamId = $client->nextStreamId();
                $client->sendRequest($streamId, 'GET', $path);
                $response = $client->readResponse($streamId);
                $this->assertSame(200, $response->status);
                $this->assertSame('body:' . $path, $response->body);
            }

            $this->assertSame([], $client->getPushPromises());
        });
    }

    #[Test]
    public function concurrentStreamLimitCapsPushes(): void
    {
        $server = $this->startHttpServer(new HttpServerOptions(http2MaxConcurrentStreams: 2));
        $handlerPaths = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$handlerPaths): ResponseInterface {
            $path = $request->getUri()->getPath();
            $handlerPaths[] = $path;

            return new Response(200, [], 'body:' . $path);
        });
        $server->setPushHandler(static function (): iterable {
            return [new PushRequest('/first'), new PushRequest('/second')];
        });

        $this->inCoroutine(function () use ($server, &$handlerPaths): void {
            $client = $this->connectClient($server);
            $client->open(true, (new Settings(enablePush: true))->toFrame());
            $mainId = $client->nextStreamId();
            $client->sendRequest($mainId, 'GET', '/main');
            $promises = $client->waitForPushPromises(1);
            $this->assertSame([2], \array_keys($promises));

            $responses = $client->readResponses([$mainId, 2]);
            $this->assertSame('body:/main', $responses[$mainId]->body);
            $this->assertSame('body:/first', $responses[2]->body);
            $this->assertCount(1, $client->getPushPromises());
            $this->assertNotContains('/second', $handlerPaths);
        });
    }

    #[Test]
    public function pushWorksOnH2cUpgradeConnection(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            return new Response(200, [], 'body:' . $request->getUri()->getPath());
        });
        $server->setPushHandler(static function (): iterable {
            return [new PushRequest('/pushed')];
        });

        $this->inCoroutine(function () use ($server): void {
            $authority = $server->getHost() . ':' . $server->getPort();
            $settingsPayload = (new Settings(enablePush: true))->toFrame()->payload;
            $encodedSettings = \rtrim(\strtr(\base64_encode($settingsPayload), '+/', '-_'), '=');
            $transport = $this->connect($server->getAddress());
            $transport->write(
                "GET /upgrade HTTP/1.1\r\n"
                . "Host: $authority\r\n"
                . "Connection: Upgrade, HTTP2-Settings\r\n"
                . "Upgrade: h2c\r\n"
                . "HTTP2-Settings: $encodedSettings\r\n\r\n"
                . ConnectionPreface::BYTES
                . FrameCodec::encode(Frame::settings('')),
            );
            $switching = $transport->readResponse();
            $this->assertSame(101, $switching->status);

            $client = new Http2TestClient($transport, $authority);
            $client->open(false);
            $promises = $client->waitForPushPromises(1);
            $this->assertArrayHasKey(2, $promises);
            $this->assertSame(1, $promises[2]['parentStreamId']);
            $this->assertSame('http', $promises[2]['pseudo'][':scheme']);
            $this->assertSame($authority, $promises[2]['pseudo'][':authority']);
            $this->assertSame('/pushed', $promises[2]['pseudo'][':path']);

            $responses = $client->readResponses([1, 2]);
            $this->assertSame('body:/upgrade', $responses[1]->body);
            $this->assertSame('body:/pushed', $responses[2]->body);
        });
    }
}
