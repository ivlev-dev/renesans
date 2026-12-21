<?php

declare(strict_types=1);

namespace Renesans\Application\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Application\Application;
use Renesans\Application\HttpKernel;
use Renesans\Application\Tests\Fixtures\ScopedProbe;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\DI\Container;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;
use Renesans\Http\Tests\Support\Http2TestClient;
use Renesans\Http\Tests\TestHttpClient;
use RuntimeException;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class HttpRequestScopeIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        Loop::reset();
        ScopedProbe::reset();
    }

    protected function tearDown(): void
    {
        Loop::reset();
        parent::tearDown();
    }

    /**
     * @param callable(Container): (callable(ServerRequestInterface): ResponseInterface) $handlerFactory
     * @return array{Application, HttpKernel, EventLoop}
     */
    private function startKernel(callable $handlerFactory, ?HttpServerOptions $options = null): array
    {
        $loop = new EventLoop();
        Loop::set($loop);
        $config = new Config([
            'http' => [
                'address' => '127.0.0.1:0',
                'options' => $options === null ? [] : ['http2_enabled' => $options->http2Enabled],
            ],
        ]);
        $app = new Application(
            $this->makeTempDirectory(),
            $config,
            new Env(),
            null,
            $loop,
        );
        $container = $app->getContainer();
        $container->scoped(ScopedProbe::class, static fn (): ScopedProbe => new ScopedProbe());
        $config->set('http.handler', $handlerFactory($container));
        $kernel = new HttpKernel($app);
        $kernel->start();

        return [$app, $kernel, $loop];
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
    public function keepAliveRequestsGetIsolatedScopesAndReleaseThemAfterEachRequest(): void
    {
        [$app, $kernel, $loop] = $this->startKernel(
            static function (Container $container): \Closure {
                return static function (ServerRequestInterface $request) use ($container): ResponseInterface {
                    $probe = $container->get(ScopedProbe::class);

                    if ($request->getUri()->getPath() === '/boom') {
                        throw new RuntimeException('boom');
                    }

                    return new Response(200, ['Content-Type' => 'text/plain'], (string) $probe->id);
                };
            },
        );

        try {
            $server = $kernel->getHttpServer();
            $result = $this->runLoop($loop, function () use ($server): array {
                $errno = 0;
                $errstr = '';
                $stream = @\stream_socket_client('tcp://' . $server->getAddress(), $errno, $errstr, 2.0);
                self::assertIsResource($stream, "Failed to connect: {$errstr} ({$errno})");
                $client = new TestHttpClient($stream);
                $host = $server->getHost() . ':' . $server->getPort();

                $client->write("GET /first HTTP/1.1\r\nHost: $host\r\n\r\n");
                $first = $client->readResponse();
                delay(0.02);
                $disposedAfterFirst = ScopedProbe::$disposed;

                $client->write("GET /second HTTP/1.1\r\nHost: $host\r\n\r\n");
                $second = $client->readResponse();
                delay(0.02);
                $disposedAfterSecond = ScopedProbe::$disposed;

                $client->write("GET /boom HTTP/1.1\r\nHost: $host\r\nConnection: close\r\n\r\n");
                $third = $client->readResponse();
                delay(0.02);
                $disposedAfterThird = ScopedProbe::$disposed;
                $client->close();

                return [
                    'first' => $first,
                    'second' => $second,
                    'third' => $third,
                    'afterFirst' => $disposedAfterFirst,
                    'afterSecond' => $disposedAfterSecond,
                    'afterThird' => $disposedAfterThird,
                ];
            });

            self::assertSame(200, $result['first']->status);
            self::assertSame(200, $result['second']->status);
            self::assertSame('1', $result['first']->body);
            self::assertSame('2', $result['second']->body);
            self::assertNotSame($result['first']->body, $result['second']->body);
            self::assertSame([1], $result['afterFirst']);
            self::assertSame([1, 2], $result['afterSecond']);
            self::assertSame(500, $result['third']->status);
            self::assertSame([1, 2, 3], $result['afterThird']);
        } finally {
            $kernel->stop(0.0);
            $app->shutdown();
        }
    }

    #[Test]
    public function http2StreamsUseIsolatedScopesAndReleaseThem(): void
    {
        [$app, $kernel, $loop] = $this->startKernel(
            static function (Container $container): \Closure {
                return static function (ServerRequestInterface $request) use ($container): ResponseInterface {
                    $probe = $container->get(ScopedProbe::class);
                    $path = $request->getUri()->getPath();

                    if ($path === '/slow') {
                        delay(0.05);
                    }

                    return new Response(200, ['Content-Type' => 'text/plain'], $path . ':' . $probe->id);
                };
            },
            new HttpServerOptions(),
        );

        try {
            $server = $kernel->getHttpServer();
            $result = $this->runLoop($loop, function () use ($server): array {
                $errno = 0;
                $errstr = '';
                $stream = @\stream_socket_client('tcp://' . $server->getAddress(), $errno, $errstr, 2.0);
                self::assertIsResource($stream, "Failed to connect: {$errstr} ({$errno})");
                $transport = new TestHttpClient($stream);
                $client = new Http2TestClient($transport, $server->getHost() . ':' . $server->getPort());
                $client->open();
                $slowId = $client->nextStreamId();
                $fastId = $client->nextStreamId();
                $client->sendRequest($slowId, 'GET', '/slow');
                $client->sendRequest($fastId, 'GET', '/fast');
                $responses = $client->readResponses([$slowId, $fastId]);
                delay(0.02);
                $disposed = ScopedProbe::$disposed;
                $client->getTransport()->close();

                return [
                    'slow' => $responses[$slowId],
                    'fast' => $responses[$fastId],
                    'disposed' => $disposed,
                ];
            });

            self::assertSame(200, $result['slow']->status);
            self::assertSame(200, $result['fast']->status);
            self::assertStringStartsWith('/slow:', $result['slow']->body);
            self::assertStringStartsWith('/fast:', $result['fast']->body);
            $slowProbeId = \substr($result['slow']->body, \strrpos($result['slow']->body, ':') + 1);
            $fastProbeId = \substr($result['fast']->body, \strrpos($result['fast']->body, ':') + 1);
            self::assertNotSame($slowProbeId, $fastProbeId);
            $disposed = $result['disposed'];
            \sort($disposed);
            self::assertSame([1, 2], $disposed);
        } finally {
            $kernel->stop(0.0);
            $app->shutdown();
        }
    }
}
