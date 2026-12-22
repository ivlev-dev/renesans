<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use RuntimeException;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/HttpTestCase.php';

final class HttpServerTest extends HttpTestCase
{
    #[Test]
    public function defaultHandlerReturns404AndDelegatesLifecycleToTcpServer(): void
    {
        $server = $this->createHttpServer();
        $this->assertFalse($server->isRunning());
        $this->assertSame($server->getServer(), $server->getServer());
        $this->assertSame(8192, $server->getOptions()->maxRequestLineBytes);

        $server->start();
        $this->assertTrue($server->isRunning());
        $this->assertSame('127.0.0.1', $server->getHost());
        $this->assertGreaterThan(0, $server->getPort());
        $this->assertStringStartsWith('127.0.0.1:', $server->getAddress());
        $this->assertSame(0, $server->getConnectionCount());

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/nothing');
            $this->assertSame(404, $response->status);
            $this->assertSame('Not Found', $response->body);
        });

        $this->stopServer($server);
        $this->assertFalse($server->isRunning());
        $this->assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function psr15HandlerWorksThroughServer(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, ['Content-Type' => 'text/plain'], 'psr:' . $request->getUri()->getPath());
            }
        });

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/psr');
            $this->assertSame(200, $response->status);
            $this->assertSame('psr:/psr', $response->body);
        });
    }

    #[Test]
    public function asyncHandlerDelayAndTwoConnectionsRunConcurrently(): void
    {
        $server = $this->startHttpServer();
        $log = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$log): ResponseInterface {
            $path = $request->getUri()->getPath();

            if ($path === '/slow') {
                $log[] = 'slow-start';
                delay(0.1);
                $log[] = 'slow-end';

                return new Response(200, [], 'slow');
            }

            $log[] = 'fast-start';
            $log[] = 'fast-end';

            return new Response(200, [], 'fast');
        });

        $result = $this->inCoroutine(function () use ($server, &$log): array {
            $client1 = $this->connect($server->getAddress());
            $client2 = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client1->write("GET /slow HTTP/1.1\r\nHost: $host\r\n\r\n");
            delay(0.01);
            $client2->write("GET /fast HTTP/1.1\r\nHost: $host\r\n\r\n");
            $response2 = $client2->readResponse();
            $response1 = $client1->readResponse();

            return [
                'fast' => $response2,
                'slow' => $response1,
                'log' => $log,
            ];
        });

        $this->assertSame('fast', $result['fast']->body);
        $this->assertSame('slow', $result['slow']->body);
        $this->assertSame(['slow-start', 'fast-start', 'fast-end', 'slow-end'], $result['log']);
    }

    #[Test]
    public function handlerReturningFutureIsAwaited(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): mixed {
            return async(static function () use ($request): ResponseInterface {
                delay(0.01);

                return new Response(200, [], 'future:' . $request->getUri()->getPath());
            });
        });

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/future');
            $this->assertSame(200, $response->status);
            $this->assertSame('future:/future', $response->body);
        });
    }

    #[Test]
    public function handlerReturningInvalidValueProduces500(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static fn (): string => 'not-a-response');

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/bad');
            $this->assertSame(500, $response->status);
            $this->assertSame('Internal Server Error', $response->body);
        });
    }

    #[Test]
    public function unhandledExceptionProducesGeneric500AndServerStaysAlive(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            if ($request->getUri()->getPath() === '/throw') {
                throw new RuntimeException('very secret details');
            }

            return new Response(200, [], 'ok');
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /throw HTTP/1.1\r\nHost: $host\r\n\r\n");
            $failed = $client->readResponse();
            $this->assertSame(500, $failed->status);
            $this->assertSame('Internal Server Error', $failed->body);
            $this->assertSame('text/plain', $failed->getHeader('Content-Type'));
            $this->assertStringNotContainsString('secret', $failed->body);

            $client->write("GET /ok HTTP/1.1\r\nHost: $host\r\n\r\n");
            $after = $client->readResponse();
            $this->assertSame(200, $after->status);
            $this->assertSame('ok', $after->body);

            $second = $this->httpRequest($server, 'GET', '/ok');
            $this->assertSame('ok', $second->body);
        });
    }

    #[Test]
    public function customErrorHandlerReceivesExceptionAndRequest(): void
    {
        $server = $this->startHttpServer();
        $captured = [];
        $server->setHandler(static function (): ResponseInterface {
            throw new RuntimeException('boom');
        });
        $server->setErrorHandler(static function (\Throwable $error, ?ServerRequestInterface $request) use (&$captured): ResponseInterface {
            $captured = [$error->getMessage(), $request?->getUri()->getPath()];

            return new Response(503, ['X-Error-Handler' => 'yes'], 'custom:' . $error->getMessage());
        });

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/fail');
            $this->assertSame(503, $response->status);
            $this->assertSame('custom:boom', $response->body);
            $this->assertSame('yes', $response->getHeader('X-Error-Handler'));
        });

        $this->assertSame(['boom', '/fail'], $captured);
    }

    #[Test]
    public function customErrorHandlerReturningFutureIsAwaited(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (): ResponseInterface {
            throw new RuntimeException('async-error');
        });
        $server->setErrorHandler(static function (\Throwable $error): mixed {
            return async(static function () use ($error): ResponseInterface {
                delay(0.01);

                return new Response(502, [], 'async-error-handler:' . $error->getMessage());
            });
        });

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/fail');
            $this->assertSame(502, $response->status);
            $this->assertSame('async-error-handler:async-error', $response->body);
        });
    }

    #[Test]
    public function failingOrInvalidErrorHandlerFallsBackTo500(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (): ResponseInterface {
            throw new RuntimeException('first');
        });
        $server->setErrorHandler(static function (): ResponseInterface {
            throw new RuntimeException('error-handler-failed');
        });

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/fail');
            $this->assertSame(500, $response->status);
            $this->assertSame('Internal Server Error', $response->body);
        });

        $server->setErrorHandler(static fn (): string => 'invalid-error-handler-result');

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/fail');
            $this->assertSame(500, $response->status);
            $this->assertSame('Internal Server Error', $response->body);
        });
    }

    #[Test]
    public function middlewareOnServerRunsInOrderShortCircuitsAndSupportsFutures(): void
    {
        $server = $this->startHttpServer();
        $log = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$log): ResponseInterface {
            $log[] = 'handler';
            $path = $request->getUri()->getPath();

            if ($path === '/short') {
                return new Response(200, [], 'reached-handler');
            }

            return new Response(200, [], 'ok');
        });

        $server->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next) use (&$log): ResponseInterface {
            $log[] = 'A:before';
            $response = $next->handle($request);
            $log[] = 'A:after';

            return $response->withHeader('X-A', '1');
        });
        $server->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next) use (&$log): mixed {
            if ($request->getUri()->getPath() === '/short') {
                $log[] = 'B:short-circuit';

                return new Response(418, [], 'short');
            }

            $log[] = 'B:before';

            return async(static function () use ($request, $next, &$log): ResponseInterface {
                delay(0.005);
                $response = $next->handle($request);
                $log[] = 'B:after';

                return $response->withHeader('X-B', '1');
            });
        });

        $this->inCoroutine(function () use ($server): void {
            $normal = $this->httpRequest($server, 'GET', '/normal');
            $this->assertSame(200, $normal->status);
            $this->assertSame('1', $normal->getHeader('X-A'));
            $this->assertSame('1', $normal->getHeader('X-B'));

            $short = $this->httpRequest($server, 'GET', '/short');
            $this->assertSame(418, $short->status);
            $this->assertSame('short', $short->body);
        });

        $this->assertSame([
            'A:before', 'B:before', 'handler', 'B:after', 'A:after',
            'A:before', 'B:short-circuit', 'A:after',
        ], $log);
    }

    #[Test]
    public function errorHandlerReceivesRequestAttributesFromMiddlewareAndRouterAndResponsePassesThroughMiddleware(): void
    {
        $server = $this->startHttpServer();
        $captured = [];
        $router = new \Renesans\Http\Router();
        $router->get('/boom/{id:\d+}', static function (): ResponseInterface {
            throw new RuntimeException('route-boom');
        });
        $server->setHandler($router);
        $server->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
            $request = $request->withAttribute('request_id', 'req-1');

            $response = $next->handle($request);

            return $response->withHeader('X-Request-Id', 'req-1');
        });
        $server->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
            $request = $request->withAttribute('middleware_marker', 'present');

            return $next->handle($request)->withHeader('X-Inner-Middleware', 'yes');
        });
        $server->setErrorHandler(static function (\Throwable $error, ?ServerRequestInterface $request) use (&$captured): ResponseInterface {
            $captured = [
                'message' => $error->getMessage(),
                'route' => $request?->getAttribute('_route'),
                'id' => $request?->getAttribute('id'),
                'request_id' => $request?->getAttribute('request_id'),
                'marker' => $request?->getAttribute('middleware_marker'),
                'has_internal_context' => $request?->getAttribute(\Renesans\Http\Internal\RequestContext::class) !== null,
            ];

            return new Response(503, ['X-Error-Handler' => 'yes'], 'handled');
        });

        $this->inCoroutine(function () use ($server, &$captured): void {
            $response = $this->httpRequest($server, 'GET', '/boom/42');

            $this->assertSame(503, $response->status);
            $this->assertSame('handled', $response->body);
            $this->assertSame('yes', $response->getHeader('X-Error-Handler'));
            $this->assertSame('req-1', $response->getHeader('X-Request-Id'));
            $this->assertSame('yes', $response->getHeader('X-Inner-Middleware'));
            $this->assertFalse($response->hasHeader('X-Renesans-Error-Response'));
        });

        $this->assertSame([
            'message' => 'route-boom',
            'route' => '/boom/{id:\d+}',
            'id' => '42',
            'request_id' => 'req-1',
            'marker' => 'present',
            'has_internal_context' => false,
        ], $captured);
    }

    #[Test]
    public function middlewareExceptionIsConvertedToResponseAndPostProcessedByOuterMiddleware(): void
    {
        $server = $this->startHttpServer();
        $captured = [];
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'ok'));
        $server->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
            return $next->handle($request)->withHeader('X-Outer', 'yes');
        });
        $server->use(static function (): ResponseInterface {
            throw new RuntimeException('inner-middleware-failed');
        });
        $server->setErrorHandler(static function (\Throwable $error, ?ServerRequestInterface $request) use (&$captured): ResponseInterface {
            $captured = [$error->getMessage(), $request?->getUri()->getPath()];

            return new Response(502, [], 'middleware error');
        });

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/mw-error');
            $this->assertSame(502, $response->status);
            $this->assertSame('middleware error', $response->body);
            $this->assertSame('yes', $response->getHeader('X-Outer'));
        });

        $this->assertSame(['inner-middleware-failed', '/mw-error'], $captured);
    }

    #[Test]
    public function gracefulStopWaitsForInFlightRequestResponse(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (): ResponseInterface {
            delay(0.05);

            return new Response(200, [], 'finished');
        });

        $result = $this->inCoroutine(function () use ($server): array {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /slow HTTP/1.1\r\nHost: $host\r\nConnection: close\r\n\r\n");
            delay(0.01);
            $stopFuture = async(static function () use ($server): void {
                $server->stop(2.0);
            });
            $response = $client->readResponse();
            await($stopFuture);

            return [$response, $server->isRunning(), $server->getConnectionCount()];
        });

        [$response, $running, $connections] = $result;
        $this->assertSame(200, $response->status);
        $this->assertSame('finished', $response->body);
        $this->assertFalse($running);
        $this->assertSame(0, $connections);
        $this->assertTrue($this->loop->isIdle());
    }
}
