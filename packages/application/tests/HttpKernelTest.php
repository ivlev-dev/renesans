<?php

declare(strict_types=1);

namespace Renesans\Application\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Application\Application;
use Renesans\Application\ContainerRequestScope;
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
use Renesans\Http\Compression\CompressionOptions;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;
use Renesans\Http\RequestScopeInterface;
use Renesans\Server\ServerOptions;
use Renesans\Server\TcpServer;
use Renesans\Server\TlsOptions;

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

    /**
     * @param array<string, mixed> $http
     * @param array<string, mixed> $appConfig
     */
    private function makeApp(array $http, array $appConfig = []): Application
    {
        $dir = $this->makeTempDirectory();
        $loop = new EventLoop();
        $config = ['app' => $appConfig, 'http' => $http];

        return new Application($dir, new \Renesans\Config\Config($config), new \Renesans\Config\Env(), null, $loop);
    }

    private function defaultHandler(): \Closure
    {
        return static fn (ServerRequestInterface $request): ResponseInterface => new Response(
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
                static fn (ServerRequestInterface $request, callable $next): ResponseInterface => $next($request),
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
    public function itMapsFullHttpServerOptionsIncludingHttp2TimeoutsAndCompression(): void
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
                'http2_enabled' => false,
                'http2_max_concurrent_streams' => 7,
                'http2_max_frame_size' => 32768,
                'http2_initial_window_size' => 4096,
                'request_header_timeout' => 2.0,
                'request_body_timeout' => 3.0,
                'max_leading_empty_lines' => 2,
                'compression' => [
                    'enabled' => true,
                    'algorithms' => ['gzip'],
                    'gzip_level' => 5,
                    'zstd_level' => 2,
                    'brotli_level' => 3,
                    'deflate_level' => 4,
                    'min_size' => 128,
                    'compressible_types' => ['text/plain'],
                    'add_vary' => false,
                    'weak_etag' => false,
                ],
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
        self::assertFalse($options->http2Enabled);
        self::assertSame(7, $options->http2MaxConcurrentStreams);
        self::assertSame(32768, $options->http2MaxFrameSize);
        self::assertSame(4096, $options->http2InitialWindowSize);
        self::assertSame(2.0, $options->requestHeaderTimeout);
        self::assertSame(3.0, $options->requestBodyTimeout);
        self::assertSame(2, $options->maxLeadingEmptyLines);
        self::assertTrue($options->compression->enabled);
        self::assertSame(['gzip'], $options->compression->algorithms);
        self::assertSame(5, $options->compression->gzipLevel);
        self::assertSame(2, $options->compression->zstdLevel);
        self::assertSame(3, $options->compression->brotliLevel);
        self::assertSame(4, $options->compression->deflateLevel);
        self::assertSame(128, $options->compression->minSize);
        self::assertSame(['text/plain'], $options->compression->compressibleTypes);
        self::assertFalse($options->compression->addVary);
        self::assertFalse($options->compression->weakEtag);
    }

    #[Test]
    public function itAcceptsCompressionOptionsInstanceAndBoolean(): void
    {
        $kernel = new HttpKernel($this->makeApp([
            'handler' => new TestHandler(),
            'options' => ['compression' => false],
        ]));

        self::assertFalse($kernel->getHttpServer()->getOptions()->compression->enabled);

        $custom = new CompressionOptions(enabled: true, algorithms: ['gzip'], minSize: 42);
        $kernel = new HttpKernel($this->makeApp([
            'handler' => new TestHandler(),
            'options' => ['compression' => $custom],
        ]));

        self::assertSame($custom, $kernel->getHttpServer()->getOptions()->compression);
    }

    #[Test]
    public function itMapsFullServerOptionsIncludingTls(): void
    {
        $kernel = new HttpKernel($this->makeApp([
            'handler' => new TestHandler(),
            'server_options' => [
                'backlog' => 64,
                'max_connections' => 123,
                'read_timeout' => 2.5,
                'write_timeout' => 3.5,
                'read_chunk_size' => 4096,
                'reuse_port' => true,
                'idle_timeout' => 7.5,
                'tls' => [
                    'local_cert' => '/tmp/cert.pem',
                    'local_key' => '/tmp/key.pem',
                    'passphrase' => 'secret',
                    'alpn_protocols' => ['h2', 'http/1.1'],
                    'verify_peer' => true,
                    'ciphers' => 'HIGH',
                    'handshake_timeout' => 1.5,
                    'allow_self_signed' => true,
                    'verify_peer_name' => false,
                    'minimum_tls_version' => '1.3',
                ],
            ],
        ]));

        $server = $kernel->getHttpServer();
        $property = new \ReflectionProperty(TcpServer::class, 'options');
        $options = $property->getValue($server->getServer());
        self::assertInstanceOf(ServerOptions::class, $options);
        self::assertSame(64, $options->backlog);
        self::assertSame(123, $options->maxConnections);
        self::assertSame(2.5, $options->readTimeout);
        self::assertSame(3.5, $options->writeTimeout);
        self::assertSame(4096, $options->readChunkSize);
        self::assertTrue($options->reusePort);
        self::assertSame(7.5, $options->idleTimeout);
        self::assertInstanceOf(TlsOptions::class, $options->tls);
        self::assertSame('/tmp/cert.pem', $options->tls->localCert);
        self::assertSame('/tmp/key.pem', $options->tls->localKey);
        self::assertSame('secret', $options->tls->passphrase);
        self::assertSame(['h2', 'http/1.1'], $options->tls->alpnProtocols);
        self::assertTrue($options->tls->verifyPeer);
        self::assertSame('HIGH', $options->tls->ciphers);
        self::assertSame(1.5, $options->tls->handshakeTimeout);
        self::assertTrue($options->tls->allowSelfSigned);
        self::assertFalse($options->tls->verifyPeerName);
        self::assertSame('1.3', $options->tls->minimumTlsVersion);
        self::assertSame($options->tls, $server->getServer()->getTlsOptions());
    }

    #[Test]
    public function itAcceptsServerOptionsInstance(): void
    {
        $serverOptions = new ServerOptions(reusePort: true, backlog: 12);
        $kernel = new HttpKernel($this->makeApp([
            'handler' => new TestHandler(),
            'server_options' => $serverOptions,
        ]));

        $property = new \ReflectionProperty(TcpServer::class, 'options');
        self::assertSame($serverOptions, $property->getValue($kernel->getHttpServer()->getServer()));
    }

    #[Test]
    public function itRejectsInvalidServerAndCompressionOptions(): void
    {
        $invalid = [
            ['server_options' => ['unknown' => 1]],
            ['server_options' => ['backlog' => '10']],
            ['server_options' => ['tls' => []]],
            ['options' => ['compression' => ['unknown' => true]]],
            ['options' => ['compression' => ['algorithms' => 'gzip']]],
            ['options' => ['http2_max_frame_size' => 100]],
        ];

        foreach ($invalid as $http) {
            try {
                (new HttpKernel($this->makeApp(['handler' => new TestHandler()] + $http)))->getHttpServer();
                self::fail('Expected ApplicationException');
            } catch (ApplicationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function itAcceptsConfiguredHttpServerInstanceAndService(): void
    {
        $app = $this->makeApp(['handler' => new TestHandler()]);
        $instance = new HttpServer('127.0.0.1:0', null, $app->getLoop());
        $kernel = new HttpKernel(new Application(
            $this->makeTempDirectory(),
            new \Renesans\Config\Config([
                'http' => ['handler' => new TestHandler(), 'server' => $instance],
            ]),
            new \Renesans\Config\Env(),
            null,
            $app->getLoop(),
        ));
        self::assertSame($instance, $kernel->getHttpServer());

        $serviceServer = new HttpServer('127.0.0.1:0', null, $app->getLoop());
        $app->getContainer()->value('app.http_server', $serviceServer);
        $kernel = new HttpKernel(new Application(
            $this->makeTempDirectory(),
            new \Renesans\Config\Config([
                'http' => ['handler' => new TestHandler(), 'server' => 'app.http_server'],
            ]),
            new \Renesans\Config\Env(),
            $app->getContainer(),
            $app->getLoop(),
        ));
        self::assertSame($serviceServer, $kernel->getHttpServer());

        $boundServer = new HttpServer('127.0.0.1:0', null, $app->getLoop());
        $boundApp = $this->makeApp([
            'handler' => new TestHandler(),
            'server' => HttpServer::class,
        ]);
        $boundApp->getContainer()->value(HttpServer::class, $boundServer);
        $kernel = new HttpKernel($boundApp);
        self::assertSame($boundServer, $kernel->getHttpServer());

        $diServer = new HttpServer('127.0.0.1:0', null, $app->getLoop());
        $diApp = $this->makeApp(['handler' => new TestHandler()]);
        $diApp->getContainer()->value(HttpServer::class, $diServer);
        $kernel = new HttpKernel($diApp);
        self::assertSame($diServer, $kernel->getHttpServer());
    }

    #[Test]
    public function itAcceptsHttpServerFactoryWithConfiguredOptions(): void
    {
        $captured = null;
        $loop = new EventLoop();
        $app = new Application(
            $this->makeTempDirectory(),
            new \Renesans\Config\Config([
                'http' => [
                    'address' => '127.0.0.1:43210',
                    'handler' => new TestHandler(),
                    'options' => [
                        'http2_enabled' => false,
                        'keep_alive_timeout' => 4.5,
                    ],
                    'server_options' => [
                        'reuse_port' => true,
                    ],
                    'server_factory' => static function (
                        string $address,
                        ServerOptions $serverOptions,
                        EventLoop $eventLoop,
                        HttpServerOptions $httpOptions,
                    ) use (&$captured): HttpServer {
                        $captured = [$address, $serverOptions, $eventLoop, $httpOptions];

                        return new HttpServer($address, $serverOptions, $eventLoop, $httpOptions);
                    },
                ],
            ]),
            new \Renesans\Config\Env(),
            null,
            $loop,
        );
        $kernel = new HttpKernel($app);
        $server = $kernel->getHttpServer();

        self::assertIsArray($captured);
        self::assertSame('127.0.0.1:43210', $captured[0]);
        self::assertInstanceOf(ServerOptions::class, $captured[1]);
        self::assertTrue($captured[1]->reusePort);
        self::assertSame($loop, $captured[2]);
        self::assertInstanceOf(HttpServerOptions::class, $captured[3]);
        self::assertFalse($captured[3]->http2Enabled);
        self::assertSame(4.5, $captured[3]->keepAliveTimeout);
        self::assertSame($server->getOptions(), $captured[3]);
    }

    #[Test]
    public function itConfiguresRequestScopeFromContainerByDefaultAndAllowsOverride(): void
    {
        $kernel = new HttpKernel($this->makeApp(['handler' => new TestHandler()]));
        self::assertInstanceOf(ContainerRequestScope::class, $kernel->getHttpServer()->getRequestScope());

        $customScope = new class () implements RequestScopeInterface {
            public int $calls = 0;

            public function run(callable $callback): mixed
            {
                $this->calls++;

                return $callback();
            }
        };
        $kernel = new HttpKernel($this->makeApp([
            'handler' => new TestHandler(),
            'request_scope' => $customScope,
        ]));
        self::assertSame($customScope, $kernel->getHttpServer()->getRequestScope());

        $disabled = new HttpKernel($this->makeApp([
            'handler' => new TestHandler(),
            'request_scope' => false,
        ]));
        self::assertNull($disabled->getHttpServer()->getRequestScope());

        $app = $this->makeApp(['handler' => new TestHandler()]);
        $server = new HttpServer('127.0.0.1:0', null, $app->getLoop(), requestScope: $customScope);
        $kernel = new HttpKernel($app, $server);
        self::assertSame($customScope, $kernel->getHttpServer()->getRequestScope());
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
