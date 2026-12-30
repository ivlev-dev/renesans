<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\EventLoop\EventLoop;
use Renesans\Http\Dev\ErrorRendererInterface;
use Renesans\Http\Events\RequestFailed;
use Renesans\Http\Events\RequestHandled;
use Renesans\Http\Events\RequestReceived;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Internal\CallableHandler;
use Renesans\Http\Internal\ConnectionReader;
use Renesans\Http\Internal\Http1BodyStream;
use Renesans\Http\Internal\HttpException;
use Renesans\Http\Internal\RequestContext;
use Renesans\Http\Internal\Server\ConnectionPrefaceDetector;
use Renesans\Http\Internal\Server\ConnectionTokens;
use Renesans\Http\Internal\Server\ErrorResponseFactory;
use Renesans\Http\Internal\Server\H2cUpgradeNegotiator;
use Renesans\Http\Internal\Server\Http2ConnectionRunner;
use Renesans\Http\Internal\Server\InternalResponseHeaders;
use Renesans\Http\Internal\Server\RequestErrorTracker;
use Renesans\Http\Internal\Server\RequestLifecycleEvents;
use Renesans\Http\Internal\Server\RequestPipeline;
use Renesans\Http\Internal\Server\RequestScopeRunner;
use Renesans\Http\Internal\Server\ServerRequestDispatcher;
use Renesans\Http\Internal\Server\UpgradeHandlerRegistry;
use Renesans\Http\Internal\Server\UpgradePipelineRunner;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Stream;
use Renesans\Http\RequestScopeInterface;
use Renesans\Http\UpgradeContext;
use Renesans\Http2\ConnectionPreface;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\GoAway;
use Renesans\Http2\Settings;
use Renesans\Server\Connection;
use Renesans\Server\Exception\ServerException;
use Renesans\Server\ServerOptions;
use RuntimeException;
use Throwable;

final class HttpServerInternalComponentsTest extends TestCase
{
    /**
     * @return array{Connection, resource, EventLoop}
     */
    private function connectionPair(): array
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);

        if ($pair === false) {
            $this->fail('Unable to create socket pair');
        }

        $loop = new EventLoop();
        $connection = new Connection(1, $pair[0], '127.0.0.1:1', '127.0.0.1:2', new ServerOptions(), $loop);

        return [$connection, $pair[1], $loop];
    }

    /**
     * @param resource $peer
     */
    private function cleanupPair(Connection $connection, mixed $peer): void
    {
        $connection->close();

        if (\is_resource($peer)) {
            \fclose($peer);
        }
    }

    private function assertHttpException(int $status, string $message, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected HttpException');
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
            $this->assertSame($message, $exception->getMessage());
        }
    }

    private static function encodeSettings(string $payload): string
    {
        return \rtrim(\strtr(\base64_encode($payload), '+/', '-_'), '=');
    }

    private static function settingsRequest(
        string $settingsHeader,
        string $version = '1.1',
    ): ServerRequest {
        return new ServerRequest(
            'GET',
            'http://example.test/upgrade?x=1',
            [
                'Host' => 'example.test',
                'Connection' => 'Upgrade, HTTP2-Settings',
                'Upgrade' => 'h2c',
                'HTTP2-Settings' => $settingsHeader,
            ],
            null,
            $version,
        );
    }

    #[Test]
    public function connectionPrefaceDetectorDerivesTimeoutFromConnectionOptions(): void
    {
        $cases = [
            [new HttpServerOptions(), 10.0],
            [new HttpServerOptions(keepAliveTimeout: 5.0, requestHeaderTimeout: 10.0), 5.0],
            [new HttpServerOptions(keepAliveTimeout: 30.0, requestHeaderTimeout: 2.0), 2.0],
            [new HttpServerOptions(keepAliveTimeout: 0.0, requestHeaderTimeout: 7.0), 7.0],
            [new HttpServerOptions(keepAliveTimeout: 5.0, requestHeaderTimeout: 0.0), 5.0],
            [new HttpServerOptions(keepAliveTimeout: 0.0, requestHeaderTimeout: 0.0), 0.0],
        ];

        foreach ($cases as [$options, $expected]) {
            $detector = new ConnectionPrefaceDetector($options);
            $this->assertSame($expected, $detector->timeout());
        }
    }

    #[Test]
    public function connectionPrefaceDetectorDetectsConsumesAndRejectsPreface(): void
    {
        [$connection, $peer, $loop] = $this->connectionPair();

        try {
            \fwrite($peer, ConnectionPreface::BYTES . 'TAIL');
            $reader = new ConnectionReader($connection, 8192);
            $detector = new ConnectionPrefaceDetector(new HttpServerOptions());

            $this->assertTrue($detector->peek($reader));
            $detector->consume($reader);
            $this->assertSame('TAIL', $reader->takeBuffered());
        } finally {
            $this->cleanupPair($connection, $peer);
        }

        [$connection, $peer, $loop] = $this->connectionPair();

        try {
            \fwrite($peer, "GET / HTTP/1.1\r\nHost: example.test\r\n\r\n");
            $reader = new ConnectionReader($connection, 8192);
            $detector = new ConnectionPrefaceDetector(new HttpServerOptions());

            $this->assertFalse($detector->peek($reader));
            $this->assertSame('GET / HTTP/1.1', $reader->readLine(64, 400));
        } finally {
            $this->cleanupPair($connection, $peer);
        }
    }

    #[Test]
    public function connectionPrefaceDetectorSendsGoAwayProtocolError(): void
    {
        [$connection, $peer, $loop] = $this->connectionPair();

        try {
            $detector = new ConnectionPrefaceDetector(new HttpServerOptions());
            $detector->sendProtocolError($connection);

            \stream_set_timeout($peer, 1);
            $header = \fread($peer, FrameCodec::HEADER_SIZE);
            $this->assertIsString($header);
            $this->assertSame(FrameCodec::HEADER_SIZE, \strlen($header));
            $decoded = FrameCodec::decodeHeader($header);
            $payload = $decoded['length'] > 0 ? \fread($peer, $decoded['length']) : '';
            $this->assertIsString($payload);
            $frame = new Frame($decoded['type'], $decoded['flags'], $decoded['streamId'], $payload);
            $goAway = GoAway::decode($frame);

            $this->assertSame(ErrorCode::PROTOCOL_ERROR->value, $goAway['errorCode']);
            $this->assertSame('Invalid HTTP/2 connection preface', $goAway['debugData']);
        } finally {
            $this->cleanupPair($connection, $peer);
        }
    }

    #[Test]
    public function h2cUpgradeDetectsUpgradeRequestsAndDecodesSettings(): void
    {
        $payload = (new Settings(initialWindowSize: 1048576))->toFrame()->payload;
        $encoded = self::encodeSettings($payload);
        $padded = $encoded . \str_repeat('=', (4 - (\strlen($encoded) % 4)) % 4);

        $this->assertSame($payload, H2cUpgradeNegotiator::decodeSettings($encoded));
        $this->assertSame($payload, H2cUpgradeNegotiator::decodeSettings('  ' . $padded . ' '));
        $this->assertSame('', H2cUpgradeNegotiator::decodeSettings('   '));

        $this->assertHttpException(
            400,
            'Invalid HTTP2-Settings header encoding',
            static fn () => H2cUpgradeNegotiator::decodeSettings('abc+def'),
        );
        $this->assertHttpException(
            400,
            'Invalid HTTP2-Settings payload length',
            static fn () => H2cUpgradeNegotiator::decodeSettings(self::encodeSettings('abcd')),
        );

        $negotiator = new H2cUpgradeNegotiator();
        $request = self::settingsRequest($encoded);
        $this->assertTrue($negotiator->isUpgradeRequest($request, ConnectionTokens::from($request)));
        $this->assertFalse($negotiator->isUpgradeRequest($request, ['keep-alive']));
        $this->assertFalse(
            $negotiator->isUpgradeRequest(
                new ServerRequest('GET', '/', ['Connection' => 'Upgrade', 'Upgrade' => 'websocket']),
                ['upgrade'],
            ),
        );
    }

    #[Test]
    public function h2cNegotiationRejectsMalformedUpgradeRequests(): void
    {
        $negotiator = new H2cUpgradeNegotiator();
        $validPayload = (new Settings(initialWindowSize: 1048576))->toFrame()->payload;
        $validEncoded = self::encodeSettings($validPayload);

        $this->assertHttpException(
            400,
            'HTTP/2 upgrade requires HTTP/1.1',
            static fn () => $negotiator->negotiate(self::settingsRequest($validEncoded, '1.0')),
        );
        $this->assertHttpException(
            400,
            'HTTP2-Settings header is required',
            static fn () => $negotiator->negotiate(new ServerRequest(
                'GET',
                '/upgrade',
                ['Connection' => 'Upgrade', 'Upgrade' => 'h2c'],
            )),
        );
        $this->assertHttpException(
            400,
            'HTTP2-Settings header is required',
            static fn () => $negotiator->negotiate(new ServerRequest(
                'GET',
                '/upgrade',
                [
                    'Connection' => 'Upgrade',
                    'Upgrade' => 'h2c',
                    'HTTP2-Settings' => [$validEncoded, $validEncoded],
                ],
            )),
        );

        $invalidSettings = self::encodeSettings(\pack('nN', Settings::ENABLE_PUSH, 2));
        $this->assertHttpException(
            400,
            'Invalid HTTP2-Settings payload',
            static fn () => $negotiator->negotiate(self::settingsRequest($invalidSettings)),
        );
    }

    #[Test]
    public function h2cNegotiationRebuildsHttp2RequestAndPreservesMetadata(): void
    {
        $payload = (new Settings(initialWindowSize: 1048576))->toFrame()->payload;
        $encoded = self::encodeSettings($payload);
        $request = new ServerRequest(
            'POST',
            'http://example.test/upgrade?x=1',
            [
                'Host' => 'example.test',
                'Connection' => 'Upgrade, HTTP2-Settings',
                'Upgrade' => 'h2c',
                'HTTP2-Settings' => $encoded,
                'Cookie' => 'a=b; c=d',
                'X-Test' => ['one', 'two'],
            ],
            new Stream('payload'),
            '1.1',
            ['REMOTE_ADDR' => '127.0.0.1'],
        );
        $request = $request
            ->withCookieParams(['a' => 'b', 'c' => 'd'])
            ->withParsedBody(['name' => 'John']);

        $upgrade = (new H2cUpgradeNegotiator())->negotiate($request);

        $this->assertSame($payload, $upgrade->settingsPayload);
        $this->assertSame('POST', $upgrade->request->getMethod());
        $this->assertSame('/upgrade', $upgrade->request->getUri()->getPath());
        $this->assertSame('x=1', $upgrade->request->getUri()->getQuery());
        $this->assertSame('2.0', $upgrade->request->getProtocolVersion());
        $this->assertSame('HTTP/2.0', $upgrade->request->getServerParams()['SERVER_PROTOCOL']);
        $this->assertSame('payload', (string) $upgrade->request->getBody());
        $this->assertSame(['a' => 'b', 'c' => 'd'], $upgrade->request->getCookieParams());
        $this->assertSame(['name' => 'John'], $upgrade->request->getParsedBody());
        $this->assertSame(['one', 'two'], $upgrade->request->getHeader('X-Test'));
        $this->assertArrayHasKey('x-test', $upgrade->request->getHeaders());
        $this->assertFalse($upgrade->request->hasHeader('Upgrade'));
        $this->assertFalse($upgrade->request->hasHeader('Connection'));
        $this->assertFalse($upgrade->request->hasHeader('HTTP2-Settings'));
        $this->assertStringContainsString('HTTP/1.1 101 Switching Protocols', $upgrade->switchingProtocolsResponse());
        $this->assertStringContainsString("Upgrade: h2c\r\n", $upgrade->switchingProtocolsResponse());
    }

    #[Test]
    public function h2cNegotiationMaterializesStreamingHttp1Body(): void
    {
        [$connection, $peer, $loop] = $this->connectionPair();

        try {
            \fwrite($peer, 'BODY-DATA');
            $reader = new ConnectionReader($connection, 8192);
            $body = new Http1BodyStream($reader, false, 9, 1024);
            $encoded = self::encodeSettings((new Settings(initialWindowSize: 1048576))->toFrame()->payload);
            $request = new ServerRequest(
                'POST',
                '/upgrade',
                [
                    'Host' => 'example.test',
                    'Connection' => 'Upgrade, HTTP2-Settings',
                    'Upgrade' => 'h2c',
                    'HTTP2-Settings' => $encoded,
                ],
                $body,
            );

            $upgrade = (new H2cUpgradeNegotiator())->negotiate($request);

            $this->assertNotInstanceOf(Http1BodyStream::class, $upgrade->request->getBody());
            $this->assertSame('BODY-DATA', (string) $upgrade->request->getBody());
        } finally {
            $this->cleanupPair($connection, $peer);
        }
    }

    #[Test]
    public function connectionTokensNormalizeHeaderValues(): void
    {
        $request = new ServerRequest('GET', '/', [
            'Connection' => ['Keep-Alive, Upgrade', ' HTTP2-Settings '],
        ]);

        $this->assertSame(
            ['keep-alive', 'upgrade', 'http2-settings'],
            ConnectionTokens::from($request),
        );
        $this->assertSame([], ConnectionTokens::from(new ServerRequest('GET', '/')));
    }

    #[Test]
    public function upgradeHandlerRegistryNormalizesRegistersAndResolves(): void
    {
        $registry = new UpgradeHandlerRegistry();
        $handler = static function (UpgradeContext $context): void {
        };

        $this->assertTrue($registry->isEmpty());

        try {
            $registry->register('  ', $handler);
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('Upgrade protocol must not be empty', $exception->getMessage());
        }

        $registry->register(' WebSocket ', $handler);
        $this->assertFalse($registry->isEmpty());

        $request = new ServerRequest('GET', '/ws', ['Connection' => 'keep-alive, Upgrade', 'Upgrade' => 'foo, WEBSOCKET']);
        $this->assertSame($handler, $registry->resolve($request, ['keep-alive', 'upgrade']));
        $this->assertNull($registry->resolve($request, ['keep-alive']));
        $this->assertNull($registry->resolve(new ServerRequest('GET', '/ws'), ['upgrade']));
        $this->assertNull(
            $registry->resolve(
                new ServerRequest('GET', '/ws', ['Connection' => 'Upgrade', 'Upgrade' => 'unknown']),
                ['upgrade'],
            ),
        );
    }

    #[Test]
    public function requestScopeRunnerRunsWithAndWithoutScope(): void
    {
        $runner = new RequestScopeRunner();
        $this->assertNull($runner->getScope());
        $this->assertSame(42, $runner->run(static fn (): int => 42));

        $scope = new class () implements RequestScopeInterface {
            public int $runs = 0;

            public function run(callable $callback): mixed
            {
                $this->runs++;

                return $callback();
            }
        };

        $runner->setScope($scope);
        $this->assertSame($scope, $runner->getScope());
        $this->assertSame('scoped', $runner->run(static fn (): string => 'scoped'));
        $this->assertSame(1, $scope->runs);

        $runner->setScope(null);
        $this->assertNull($runner->getScope());
    }

    #[Test]
    public function requestPipelineBuildsMiddlewareChainAndDefaultHandler(): void
    {
        $pipeline = new RequestPipeline(new ErrorResponseFactory(), new RequestErrorTracker());
        $request = new ServerRequest('GET', '/missing');

        $notFound = $pipeline->dispatcher()->handle($request);
        $this->assertSame(404, $notFound->getStatusCode());
        $this->assertSame('Not Found', (string) $notFound->getBody());
        $this->assertSame('text/plain', $notFound->getHeaderLine('Content-Type'));

        $log = [];
        $pipeline->setHandler(static function (ServerRequestInterface $request) use (&$log): ResponseInterface {
            $log[] = 'handler';

            return new Response(200, [], 'ok');
        });
        $pipeline->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next) use (&$log): ResponseInterface {
            $log[] = 'A:before';
            $response = $next->handle($request);
            $log[] = 'A:after';

            return $response->withHeader('X-A', '1');
        });
        $pipeline->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next) use (&$log): ResponseInterface {
            $log[] = 'B:before';
            $response = $next->handle($request);
            $log[] = 'B:after';

            return $response->withHeader('X-B', '1');
        });

        $response = $pipeline->dispatcher()->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('1', $response->getHeaderLine('X-A'));
        $this->assertSame('1', $response->getHeaderLine('X-B'));
        $this->assertSame(['A:before', 'B:before', 'handler', 'B:after', 'A:after'], $log);
    }

    #[Test]
    public function requestPipelineErrorBoundaryPreservesMiddlewareAttributesAndMarksResponse(): void
    {
        $errors = new ErrorResponseFactory();
        $captured = [];
        $errors->setErrorHandler(static function (Throwable $error, ?ServerRequestInterface $request) use (&$captured): ResponseInterface {
            $captured = [
                $error->getMessage(),
                $request?->getAttribute('marker'),
                $request?->getAttribute(RequestContext::class) !== null,
            ];

            return new Response(503, [], 'handled');
        });
        $tracker = new RequestErrorTracker();
        $pipeline = new RequestPipeline($errors, $tracker);
        $pipeline->setHandler(static function (): ResponseInterface {
            throw new RuntimeException('handler-failed');
        });
        $pipeline->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
            return $next->handle($request->withAttribute('marker', 'yes'))->withHeader('X-Outer', '1');
        });

        $response = $pipeline->dispatcher()->handle(new ServerRequest('GET', '/boom'));

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('handled', (string) $response->getBody());
        $this->assertSame('1', $response->getHeaderLine('X-Outer'));
        $this->assertSame('1', $response->getHeaderLine(InternalResponseHeaders::ERROR_RESPONSE));
        $this->assertSame(['handler-failed', 'yes', false], $captured);

        $context = new RequestContext(new ServerRequest('GET', '/direct'));
        $direct = $pipeline->resolveError(
            new RuntimeException('direct-failed'),
            new ServerRequest('GET', '/direct'),
        );
        $this->assertSame('1', $direct->getHeaderLine(InternalResponseHeaders::ERROR_RESPONSE));
        $tracker->record($context, new RuntimeException('tracked'));
        $this->assertSame('tracked', $tracker->take($context)?->getMessage());
        $this->assertNull($tracker->take($context));
    }

    #[Test]
    public function requestLifecycleEventsToleratesDispatcherFailures(): void
    {
        $sink = new class () implements EventDispatcherInterface {
            /** @var list<object> */
            public array $events = [];

            public bool $fail = false;

            public function dispatch(object $event): object
            {
                if ($this->fail) {
                    throw new RuntimeException('dispatcher-failed');
                }

                $this->events[] = $event;

                return $event;
            }
        };

        $lifecycle = new RequestLifecycleEvents($sink);
        $event = new RequestReceived(new ServerRequest('GET', '/'));
        $lifecycle->publish($event);
        $this->assertSame([$event], $sink->events);
        $this->assertSame($sink, $lifecycle->getEventDispatcher());

        $sink->fail = true;
        $lifecycle->publish(new RequestHandled(new ServerRequest('GET', '/'), new Response(200)));

        $lifecycle->setEventDispatcher(null);
        $this->assertNull($lifecycle->getEventDispatcher());
        $lifecycle->publish($event);
    }

    #[Test]
    public function serverRequestDispatcherPublishesLifecycleEventsAndStripsContext(): void
    {
        $sink = new class () implements EventDispatcherInterface {
            /** @var list<object> */
            public array $events = [];

            public function dispatch(object $event): object
            {
                $this->events[] = $event;

                return $event;
            }
        };

        $errors = new ErrorResponseFactory();
        $errors->setErrorHandler(static fn (Throwable $error): ResponseInterface => new Response(502, [], 'recovered'));
        $tracker = new RequestErrorTracker();
        $pipeline = new RequestPipeline($errors, $tracker);
        $pipeline->setHandler(static function (): ResponseInterface {
            throw new RuntimeException('boom');
        });
        $dispatcher = new ServerRequestDispatcher($pipeline, new RequestLifecycleEvents($sink), $tracker);

        $response = $dispatcher->dispatch(new ServerRequest('GET', '/path'));

        $this->assertSame(502, $response->getStatusCode());
        $this->assertFalse($response->hasHeader(InternalResponseHeaders::ERROR_RESPONSE));
        $this->assertCount(3, $sink->events);
        $this->assertInstanceOf(RequestReceived::class, $sink->events[0]);
        $this->assertInstanceOf(RequestFailed::class, $sink->events[1]);
        $this->assertInstanceOf(RequestHandled::class, $sink->events[2]);

        $failed = $sink->events[1];
        $this->assertSame('boom', $failed->getError()->getMessage());
        $this->assertSame(502, $failed->getResponse()?->getStatusCode());
        $this->assertNull($failed->getRequest()->getAttribute(RequestContext::class));

        $handled = $sink->events[2];
        $this->assertSame(502, $handled->getResponse()->getStatusCode());
        $this->assertNull($handled->getRequest()->getAttribute(RequestContext::class));
    }

    #[Test]
    public function errorResponseFactoryHandlesInternalErrorsRendererAndProblemDetails(): void
    {
        $factory = new ErrorResponseFactory();
        $internal = $factory->resolve(new HttpException(413), new ServerRequest('GET', '/'));
        $this->assertSame(413, $internal->getStatusCode());
        $this->assertSame('application/problem+json', $internal->getHeaderLine('Content-Type'));
        $payload = \json_decode((string) $internal->getBody(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame('Content Too Large', $payload['detail']);
        $this->assertSame('close', $internal->getHeaderLine('Connection'));

        $handlerCalled = false;
        $factory->setErrorHandler(static function () use (&$handlerCalled): ResponseInterface {
            $handlerCalled = true;

            return new Response(503, [], 'custom');
        });
        $custom = $factory->resolve(new HttpException(413), new ServerRequest('GET', '/'));
        $this->assertSame(503, $custom->getStatusCode());
        $this->assertTrue($handlerCalled);

        $renderer = new class () implements ErrorRendererInterface {
            /** @var list<array{string, bool}> */
            public array $calls = [];

            public function render(
                Throwable $error,
                ?ServerRequestInterface $request = null,
                bool $debug = false,
            ): ResponseInterface {
                $this->calls[] = [$error->getMessage(), $debug];

                return new Response(598, ['Content-Type' => 'text/plain'], 'rendered');
            }
        };
        $factory->setErrorDebug(true);
        $factory->setErrorRenderer($renderer);
        $factory->setProblemDetails(true);
        $factory->setErrorHandler(static fn (): string => 'invalid-error-handler-result');

        $rendered = $factory->resolve(new RuntimeException('render-me'), new ServerRequest('GET', '/'));
        $this->assertSame(598, $rendered->getStatusCode());
        $this->assertSame('rendered', (string) $rendered->getBody());
        $this->assertSame([['render-me', true]], $renderer->calls);

        $problemFactory = new ErrorResponseFactory();
        $problem = $problemFactory->resolve(
            new RuntimeException('json'),
            new ServerRequest('GET', '/', ['Accept' => 'application/json']),
        );
        $this->assertSame(500, $problem->getStatusCode());
        $this->assertStringStartsWith('application/problem+json', $problem->getHeaderLine('Content-Type'));

        $plainFactory = new ErrorResponseFactory();
        $plain = $plainFactory->resolve(new RuntimeException('plain'), new ServerRequest('GET', '/'));
        $this->assertSame(500, $plain->getStatusCode());
        $this->assertSame('Internal Server Error', (string) $plain->getBody());
        $this->assertSame('text/plain', $plain->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function upgradePipelineRunnerRunsMiddlewareAndReturnsFinalRequestWithoutContext(): void
    {
        $errors = new ErrorResponseFactory();
        $tracker = new RequestErrorTracker();
        $pipeline = new RequestPipeline($errors, $tracker);
        $pipeline->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
            return $next->handle($request->withAttribute('middleware', 'seen'))->withHeader('X-Middleware', '1');
        });
        $runner = new UpgradePipelineRunner($pipeline, $tracker);
        $sawContext = false;
        $terminator = new CallableHandler(function (ServerRequestInterface $request) use (&$sawContext): ResponseInterface {
            $sawContext = $request->getAttribute(RequestContext::class) instanceof RequestContext;

            return new Response(101, [], '');
        });

        [$response, $finalRequest] = $runner->run(new ServerRequest('GET', '/ws'), $terminator);

        $this->assertTrue($sawContext);
        $this->assertSame(101, $response->getStatusCode());
        $this->assertSame('1', $response->getHeaderLine('X-Middleware'));
        $this->assertSame('seen', $finalRequest->getAttribute('middleware'));
        $this->assertNull($finalRequest->getAttribute(RequestContext::class));

        $errors->setErrorHandler(static function (Throwable $error, ?ServerRequestInterface $request): ResponseInterface {
            return new Response(503, [], (string) $request?->getAttribute('middleware'));
        });
        $failingTerminator = new CallableHandler(static function (): ResponseInterface {
            throw new RuntimeException('upgrade-failed');
        });

        [$failedResponse, $failedRequest] = $runner->run(new ServerRequest('GET', '/ws'), $failingTerminator);

        $this->assertSame(503, $failedResponse->getStatusCode());
        $this->assertSame('seen', (string) $failedResponse->getBody());
        $this->assertSame('1', $failedResponse->getHeaderLine(InternalResponseHeaders::ERROR_RESPONSE));
        $this->assertNull($failedRequest->getAttribute(RequestContext::class));
    }

    #[Test]
    public function http2ConnectionRunnerRoutesConnectionsToWebTransportExclusively(): void
    {
        [$connection, $peer, $loop] = $this->connectionPair();

        try {
            $dispatchCalled = false;
            $runner = new Http2ConnectionRunner(
                new HttpServerOptions(),
                static function (ServerRequestInterface $request) use (&$dispatchCalled): ResponseInterface {
                    $dispatchCalled = true;

                    return new Response(200);
                },
                new RequestScopeRunner(),
            );
            $captured = [];
            $runner->setWebTransportHandler(
                static function (Connection $connection, string $initialData) use (&$captured): void {
                    $captured = [$connection, $initialData];
                },
            );

            $runner->serve($connection, 'buffered-bytes');

            $this->assertSame([$connection, 'buffered-bytes'], $captured);
            $this->assertFalse($dispatchCalled);

            $webTransportCalls = 0;
            $builtInRunner = new Http2ConnectionRunner(
                new HttpServerOptions(),
                static fn (ServerRequestInterface $request): ResponseInterface => new Response(200),
                new RequestScopeRunner(),
            );
            $builtInRunner->setWebTransportHandler(static function () use (&$webTransportCalls): void {
                $webTransportCalls++;
            });

            $connection->close();
            $builtInRunner->runBuiltIn($connection, '', false);

            $this->assertSame(0, $webTransportCalls);
        } finally {
            $this->cleanupPair($connection, $peer);
        }
    }

    #[Test]
    public function facadeDelegatesLifecycleAndTlsReloadToTcpServer(): void
    {
        $loop = new EventLoop();
        $options = new HttpServerOptions();
        $scope = new class () implements RequestScopeInterface {
            public function run(callable $callback): mixed
            {
                return $callback();
            }
        };
        $server = new HttpServer('127.0.0.1:0', null, $loop, $options, $scope);

        try {
            $this->assertSame($options, $server->getOptions());
            $this->assertSame($scope, $server->getRequestScope());
            $this->assertFalse($server->isRunning());

            $server->start();

            $this->assertTrue($server->isRunning());
            $this->assertSame($loop, $server->getLoop());
            $this->assertSame('127.0.0.1', $server->getHost());
            $this->assertGreaterThan(0, $server->getPort());
            $this->assertStringStartsWith('127.0.0.1:', $server->getAddress());
            $this->assertSame(0, $server->getConnectionCount());

            foreach (['reloadTlsCertificates', 'reload'] as $method) {
                try {
                    $server->{$method}();
                    $this->fail('Expected ServerException');
                } catch (ServerException $exception) {
                    $this->assertSame('TLS is not configured', $exception->getMessage());
                }
            }
        } finally {
            $server->stop(0.0);
        }

        $this->assertFalse($server->isRunning());
    }

    #[Test]
    public function facadeConfigurationSettersRoundTrip(): void
    {
        $loop = new EventLoop();
        $server = new HttpServer('127.0.0.1:0', null, $loop);
        $renderer = new class () implements ErrorRendererInterface {
            public function render(
                Throwable $error,
                ?ServerRequestInterface $request = null,
                bool $debug = false,
            ): ResponseInterface {
                return new Response(500, [], 'error');
            }
        };
        $dispatcher = new class () implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        };
        $upgrade = static function (UpgradeContext $context): void {
        };
        $push = static fn (ServerRequestInterface $request): iterable => [];

        $server
            ->setProblemDetails()
            ->setErrorDebug()
            ->setErrorRenderer($renderer)
            ->setEventDispatcher($dispatcher)
            ->setErrorHandler(static fn (): ResponseInterface => new Response(500))
            ->setPushHandler($push)
            ->onUpgrade('websocket', $upgrade)
            ->onWebTransport(static function (Connection $connection, string $initialData): void {
            });

        $this->assertTrue($server->isProblemDetailsEnabled());
        $this->assertTrue($server->isErrorDebugEnabled());
        $this->assertSame($renderer, $server->getErrorRenderer());
        $this->assertSame($dispatcher, $server->getEventDispatcher());

        $server
            ->setProblemDetails(false)
            ->setErrorDebug(false)
            ->setErrorRenderer(null)
            ->setEventDispatcher(null)
            ->setErrorHandler(null)
            ->onPush(null);

        $this->assertFalse($server->isProblemDetailsEnabled());
        $this->assertFalse($server->isErrorDebugEnabled());
        $this->assertNull($server->getErrorRenderer());
        $this->assertNull($server->getEventDispatcher());
    }
}
