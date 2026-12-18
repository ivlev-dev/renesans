<?php

declare(strict_types=1);

namespace Renesans\Application\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Application\Application;
use Renesans\Application\Exception\ApplicationException;
use Renesans\Application\HttpKernel;
use Renesans\Application\Tests\Fixtures\InvokableHandler;
use Renesans\Application\Tests\Fixtures\InvokableMiddleware;
use Renesans\Application\Tests\Fixtures\NotCallableValue;
use Renesans\Application\Tests\Fixtures\SignalProvider;
use Renesans\Application\Tests\Fixtures\TestErrorHandler;
use Renesans\Application\Tests\Fixtures\TestHandler;
use Renesans\Application\Tests\Fixtures\TestMiddleware;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;

final class HttpKernelTest extends TestCase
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

    private function makeApp(array $http, array $appConfig = []): Application
    {
        $dir = $this->makeTempDirectory();
        $loop = new EventLoop();
        $config = ['app' => $appConfig, 'http' => $http];

        return new Application($dir, new \Renesans\Config\Config($config), new \Renesans\Config\Env(), null, $loop);
    }

    private function defaultHandler(): \Closure
    {
        return static fn(ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['Content-Type' => 'text/plain'],
            'ok',
        );
    }

    #[Test]
    public function itRequiresHttpHandler(): void
    {
        $kernel = new HttpKernel($this->makeApp([]));

        $this->expectException(ApplicationException::class);
        $kernel->getHttpServer();
    }

    #[Test]
    public function itRejectsInvalidHttpHandler(): void
    {
        $kernel = new HttpKernel($this->makeApp(['handler' => new NotCallableValue()]));

        $this->expectException(ApplicationException::class);
        $kernel->getHttpServer();
    }

    #[Test]
    public function itResolvesHandlerFromClosure(): void
    {
        $handler = $this->defaultHandler();
        $kernel = new HttpKernel($this->makeApp(['handler' => $handler]));

        self::assertInstanceOf(HttpServer::class, $kernel->getHttpServer());
    }

    #[Test]
    public function itResolvesHandlerFromObject(): void
    {
        $kernel = new HttpKernel($this->makeApp(['handler' => new TestHandler()]));

        self::assertInstanceOf(HttpServer::class, $kernel->getHttpServer());
    }

    #[Test]
    public function itResolvesHandlerFromInvokableObject(): void
    {
        $kernel = new HttpKernel($this->makeApp(['handler' => new InvokableHandler()]));

        self::assertInstanceOf(HttpServer::class, $kernel->getHttpServer());
    }

    #[Test]
    public function itResolvesHandlerFromFunctionString(): void
    {
        $kernel = new HttpKernel($this->makeApp(['handler' => __NAMESPACE__ . '\\Fixtures\\test_handler_function']));

        self::assertInstanceOf(HttpServer::class, $kernel->getHttpServer());
    }

    #[Test]
    public function itResolvesHandlerFromClassString(): void
    {
        $kernel = new HttpKernel($this->makeApp(['handler' => TestHandler::class]));

        self::assertInstanceOf(HttpServer::class, $kernel->getHttpServer());
    }

    #[Test]
    public function itResolvesHandlerFromServiceId(): void
    {
        $app = $this->makeApp(['handler' => 'app.handler']);
        $app->getContainer()->value('app.handler', new TestHandler());
        $kernel = new HttpKernel($app);

        self::assertInstanceOf(HttpServer::class, $kernel->getHttpServer());
    }

    #[Test]
    public function itRejectsUnknownHandlerString(): void
    {
        $kernel = new HttpKernel($this->makeApp(['handler' => 'missing.handler']));

        $this->expectException(ApplicationException::class);
        $kernel->getHttpServer();
    }

    #[Test]
    public function itResolvesMiddlewareEntries(): void
    {
        $app = $this->makeApp([
            'handler' => new TestHandler(),
            'middleware' => [
                new TestMiddleware(),
                new InvokableMiddleware(),
                static fn(ServerRequestInterface $request, callable $next): ResponseInterface => $next($request),
                TestMiddleware::class,
                'app.middleware',
            ],
        ]);
        $app->getContainer()->value('app.middleware', new TestMiddleware());
        $kernel = new HttpKernel($app);

        self::assertInstanceOf(HttpServer::class, $kernel->getHttpServer());
    }

    #[Test]
    public function itRejectsNonArrayMiddleware(): void
    {
        $kernel = new HttpKernel($this->makeApp([
            'handler' => new TestHandler(),
            'middleware' => 'invalid',
        ]));

        $this->expectException(ApplicationException::class);
        $kernel->getHttpServer();
    }

    #[Test]
    public function itRejectsInvalidMiddlewareEntry(): void
    {
        $kernel = new HttpKernel($this->makeApp([
            'handler' => new TestHandler(),
            'middleware' => [new NotCallableValue()],
        ]));

        $this->expectException(ApplicationException::class);
        $kernel->getHttpServer();
    }

    #[Test]
    public function itSetsErrorHandler(): void
    {
        $kernel = new HttpKernel($this->makeApp([
            'handler' => new TestHandler(),
            'error_handler' => new TestErrorHandler(),
        ]));

        self::assertInstanceOf(HttpServer::class, $kernel->getHttpServer());
    }

    #[Test]
    public function itSetsErrorHandlerFromClassString(): void
    {
        $kernel = new HttpKernel($this->makeApp([
            'handler' => new TestHandler(),
            'error_handler' => TestErrorHandler::class,
        ]));

        self::assertInstanceOf(HttpServer::class, $kernel->getHttpServer());
    }

    #[Test]
    public function itRejectsInvalidErrorHandler(): void
    {
        $kernel = new HttpKernel($this->makeApp([
            'handler' => new TestHandler(),
            'error_handler' => new NotCallableValue(),
        ]));

        $this->expectException(ApplicationException::class);
        $kernel->getHttpServer();
    }

    #[Test]
    public function itMapsHttpOptions(): void
    {
        $kernel = new HttpKernel($this->makeApp([
            'handler' => new TestHandler(),
            'options' => [
                'max_request_line_bytes' => 1024,
                'max_header_bytes' => 2048,
                'max_header_count' => 10,
                'max_body_bytes' => 4096,
                'keep_alive_timeout' => 1.5,
                'read_chunk_size' => 512,
                'include_date_header' => false,
            ],
        ]));

        $options = $kernel->getHttpServer()->getOptions();

        self::assertSame(1024, $options->maxRequestLineBytes);
        self::assertSame(2048, $options->maxHeaderBytes);
        self::assertSame(10, $options->maxHeaderCount);
        self::assertSame(4096, $options->maxBodyBytes);
        self::assertSame(1.5, $options->keepAliveTimeout);
        self::assertSame(512, $options->readChunkSize);
        self::assertFalse($options->includeDateHeader);
    }

    #[Test]
    public function itRejectsUnknownHttpOption(): void
    {
        $kernel = new HttpKernel($this->makeApp([
            'handler' => new TestHandler(),
            'options' => ['unknown_option' => 1],
        ]));

        $this->expectException(ApplicationException::class);
        $kernel->getHttpServer();
    }

    #[Test]
    public function itUsesCustomAddress(): void
    {
        $app = $this->makeApp([
            'address' => '127.0.0.1:0',
            'handler' => new TestHandler(),
        ]);
        $kernel = new HttpKernel($app);

        try {
            $kernel->start();
            self::assertSame('127.0.0.1', $kernel->getHttpServer()->getHost());
            self::assertGreaterThan(0, $kernel->getHttpServer()->getPort());
        } finally {
            $kernel->stop();
        }
    }

    #[Test]
    public function itHandlesRealHttpRequest(): void
    {
        $app = $this->makeApp([
            'address' => '127.0.0.1:0',
            'handler' => new TestHandler(),
        ]);
        $kernel = new HttpKernel($app);

        try {
            $kernel->start();
            $port = $kernel->getHttpServer()->getPort();
            $client = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 2.0);

            self::assertIsResource($client, "Failed to connect: {$errstr} ({$errno})");
            stream_set_blocking($client, false);
            fwrite($client, "GET / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");

            $response = '';

            for ($i = 0; $i < 100; $i++) {
                $app->getLoop()->runOnce(\Time\Duration::fromMilliseconds(50));
                $chunk = fread($client, 8192);

                if (is_string($chunk) && $chunk !== '') {
                    $response .= $chunk;
                }

                if (str_contains($response, "\r\n\r\nhandler") || feof($client)) {
                    break;
                }
            }

            fclose($client);

            self::assertStringContainsString('HTTP/1.1 200 OK', $response);
            self::assertStringContainsString("\r\n\r\nhandler", $response);
        } finally {
            $kernel->stop();
        }
    }

    #[Test]
    public function itStartsAndStopsHttpServer(): void
    {
        $app = $this->makeApp([
            'address' => '127.0.0.1:0',
            'handler' => new TestHandler(),
        ]);
        $kernel = new HttpKernel($app);

        try {
            self::assertFalse($kernel->isRunning());
            $kernel->start();
            self::assertTrue($kernel->isRunning());
            self::assertTrue($app->isBooted());
            self::assertGreaterThan(0, $kernel->getHttpServer()->getPort());

            $kernel->stop();
            self::assertFalse($kernel->isRunning());

            $kernel->start();
            self::assertTrue($kernel->isRunning());
        } finally {
            $kernel->stop();
        }
    }

    #[Test]
    public function itUsesProvidedServer(): void
    {
        $app = $this->makeApp(['handler' => new TestHandler()]);
        $server = new HttpServer('127.0.0.1:0', null, $app->getLoop());
        $kernel = new HttpKernel($app, $server);

        self::assertSame($server, $kernel->getHttpServer());

        try {
            $kernel->start();
            self::assertTrue($server->isRunning());
            self::assertGreaterThan(0, $server->getPort());
        } finally {
            $kernel->stop();
        }
    }

    #[Test]
    public function itReturnsFromRunOnSignalAndShutsDown(): void
    {
        $dir = $this->makeTempDirectory();
        $app = new Application($dir, new \Renesans\Config\Config([
            'http' => [
                'address' => '127.0.0.1:0',
                'handler' => new TestHandler(),
            ],
        ]), new \Renesans\Config\Env());
        $app->register(new SignalProvider());
        $app->onShutdown(static function (): void {
        });
        $kernel = new HttpKernel($app);

        try {
            $kernel->run();
            self::assertFalse($kernel->isRunning());
            self::assertTrue($app->isShutdown());
        } finally {
            $kernel->stop();
        }
    }
}
