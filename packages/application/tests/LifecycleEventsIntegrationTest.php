<?php

declare(strict_types=1);

namespace Renesans\Application\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Application\Application;
use Renesans\Application\Events\ApplicationBooted;
use Renesans\Application\Events\ApplicationBooting;
use Renesans\Application\Events\ApplicationShutdown;
use Renesans\Application\Events\ApplicationShuttingDown;
use Renesans\Application\HttpKernel;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Events\EventDispatcher;
use Renesans\Bindings\Events\EventServiceProvider;
use Renesans\Http\Events\RequestFailed;
use Renesans\Http\Events\RequestHandled;
use Renesans\Http\Events\RequestReceived;
use Renesans\Http\Message\Response;
use Renesans\Http\Router;
use Renesans\Http\Tests\TestHttpClient;
use RuntimeException;
use Time\Duration;

use function Renesans\Coroutine\async;

final class LifecycleEventsIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        Loop::reset();
    }

    protected function tearDown(): void
    {
        Loop::reset();
        parent::tearDown();
    }

    private function runLoop(EventLoop $loop, callable $callback, float $timeout = 4.0): mixed
    {
        $future = async($callback);
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            if (\hrtime(true) >= $deadline) {
                $this->fail('Future was not settled in time');
            }

            $loop->runOnce(Duration::fromMilliseconds(10));
        }

        return $future->await();
    }

    #[Test]
    public function applicationAndHttpLifecycleEventsFlowThroughEventServiceProvider(): void
    {
        $loop = new EventLoop();
        Loop::set($loop);
        $events = [];

        $router = new Router();
        $router->get('/ok', static fn (): ResponseInterface => new Response(
            200,
            ['Content-Type' => 'text/plain'],
            'ok',
        ));
        $router->get('/boom', static function (): ResponseInterface {
            throw new RuntimeException('integration boom');
        });

        $config = new Config([
            'app' => [
                'providers' => [EventServiceProvider::class],
            ],
            'events' => [
                'listeners' => [
                    ApplicationBooting::class => static function (ApplicationBooting $event) use (&$events): void {
                        $events[] = 'booting:' . ($event->getApplication()->isBooted() ? 'booted' : 'not-booted');
                    },
                    ApplicationBooted::class => static function (ApplicationBooted $event) use (&$events): void {
                        $events[] = 'booted:' . ($event->getApplication()->isBooted() ? 'booted' : 'not-booted');
                    },
                    RequestReceived::class => static function (RequestReceived $event) use (&$events): void {
                        $events[] = 'received:' . $event->getRoute() . ':' . ($event->getRequestId() ?? 'none');
                    },
                    RequestFailed::class => static function (RequestFailed $event) use (&$events): void {
                        $events[] = 'failed:' . $event->getError()->getMessage()
                            . ':' . ($event->getResponse()?->getStatusCode() ?? 0)
                            . ':' . $event->getRoute()
                            . ':' . ($event->getRequestId() ?? 'none');
                    },
                    RequestHandled::class => static function (RequestHandled $event) use (&$events): void {
                        $events[] = 'handled:' . $event->getResponse()->getStatusCode()
                            . ':' . $event->getRoute()
                            . ':' . ($event->getRequestId() ?? 'none');
                    },
                    ApplicationShuttingDown::class => static function (ApplicationShuttingDown $event) use (&$events): void {
                        $events[] = 'shutting_down:' . ($event->getApplication()->isBooted() ? 'booted' : 'not-booted');
                    },
                    ApplicationShutdown::class => static function (ApplicationShutdown $event) use (&$events): void {
                        $events[] = 'shutdown:' . ($event->getApplication()->isShutdown() ? 'shutdown' : 'open');
                    },
                ],
            ],
            'http' => [
                'address' => '127.0.0.1:0',
                'handler' => $router,
                'middleware' => [
                    static function (
                        ServerRequestInterface $request,
                        RequestHandlerInterface $next,
                    ): ResponseInterface {
                        $requestId = trim($request->getHeaderLine('X-Request-Id'));

                        if ($requestId === '') {
                            $requestId = 'generated';
                        }

                        return $next->handle($request->withAttribute('request_id', $requestId));
                    },
                ],
                'error_handler' => static function (\Throwable $error, ?ServerRequestInterface $request): ResponseInterface {
                    return new Response(
                        503,
                        ['Content-Type' => 'text/plain'],
                        'error:' . $error->getMessage() . ':' . ($request?->getAttribute('_route') ?? 'no-route'),
                    );
                },
            ],
        ]);
        $app = new Application($this->makeTempDirectory(), $config, new Env(), null, $loop);
        $kernel = new HttpKernel($app);
        $kernel->start();

        try {
            self::assertInstanceOf(
                EventDispatcher::class,
                $kernel->getHttpServer()->getEventDispatcher(),
            );

            $responses = $this->runLoop($loop, function () use ($kernel): array {
                $server = $kernel->getHttpServer();
                $host = $server->getHost() . ':' . $server->getPort();

                $errno = 0;
                $errstr = '';
                $stream = @\stream_socket_client('tcp://' . $server->getAddress(), $errno, $errstr, 2.0);
                self::assertIsResource($stream, "Failed to connect: {$errstr} ({$errno})");
                $client = new TestHttpClient($stream);
                $client->write(
                    "GET /ok HTTP/1.1\r\nHost: $host\r\nX-Request-Id: h1-ok\r\nConnection: close\r\n\r\n",
                );
                $ok = $client->readResponse();
                $client->close();

                $stream = @\stream_socket_client('tcp://' . $server->getAddress(), $errno, $errstr, 2.0);
                self::assertIsResource($stream, "Failed to connect: {$errstr} ({$errno})");
                $client = new TestHttpClient($stream);
                $client->write(
                    "GET /boom HTTP/1.1\r\nHost: $host\r\nX-Request-Id: h1-boom\r\nConnection: close\r\n\r\n",
                );
                $boom = $client->readResponse();
                $client->close();

                return ['ok' => $ok, 'boom' => $boom];
            });

            self::assertSame(200, $responses['ok']->status);
            self::assertSame('ok', $responses['ok']->body);
            self::assertSame(503, $responses['boom']->status);
            self::assertSame('error:integration boom:/boom', $responses['boom']->body);
        } finally {
            $kernel->stop(0.0);
            $app->shutdown();
        }

        self::assertSame([
            'booting:not-booted',
            'booted:booted',
            'received:/ok:h1-ok',
            'handled:200:/ok:h1-ok',
            'received:/boom:h1-boom',
            'failed:integration boom:503:/boom:h1-boom',
            'handled:503:/boom:h1-boom',
            'shutting_down:booted',
            'shutdown:shutdown',
        ], $events);
    }

    #[Test]
    public function httpKernelWorksWithoutRegisteredEventDispatcher(): void
    {
        $app = new Application($this->makeTempDirectory(), new Config([
            'http' => [
                'address' => '127.0.0.1:0',
                'handler' => static fn (): ResponseInterface => new Response(200, [], 'no-events'),
            ],
        ]), new Env());
        $kernel = new HttpKernel($app);

        self::assertNull($kernel->getHttpServer()->getEventDispatcher());
    }
}
