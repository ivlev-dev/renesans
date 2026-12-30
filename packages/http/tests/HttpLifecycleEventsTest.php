<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Events\EventDispatcher;
use Renesans\Http\Events\RequestFailed;
use Renesans\Http\Events\RequestHandled;
use Renesans\Http\Events\RequestReceived;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;
use Renesans\Http\Router;
use Renesans\Http\Tests\Support\Http2TestClient;
use RuntimeException;

use function Renesans\Coroutine\delay;

require_once __DIR__ . '/HttpTestCase.php';
require_once __DIR__ . '/Support/Http2Response.php';
require_once __DIR__ . '/Support/Http2TestClient.php';

final class HttpLifecycleEventsTest extends HttpTestCase
{
    private function startEventServer(?EventDispatcher $dispatcher = null, ?HttpServerOptions $options = null): HttpServer
    {
        $server = $this->createHttpServer($options);

        if ($dispatcher !== null) {
            $server->setEventDispatcher($dispatcher);
        }

        $server->use(static function (
            ServerRequestInterface $request,
            RequestHandlerInterface $next,
        ): ResponseInterface {
            $requestId = trim($request->getHeaderLine('X-Request-Id'));

            if ($requestId === '') {
                $requestId = 'generated';
            }

            return $next->handle($request->withAttribute('request_id', $requestId));
        });

        $server->start();

        return $server;
    }

    #[Test]
    public function publishesRequestReceivedAndRequestHandledForHttp1(): void
    {
        $dispatcher = new EventDispatcher();
        $events = [];
        $dispatcher->listen(RequestReceived::class, static function (RequestReceived $event) use (&$events): void {
            $events[] = [
                'type' => 'received',
                'method' => $event->getRequest()->getMethod(),
                'path' => $event->getRequest()->getUri()->getPath(),
                'route' => $event->getRoute(),
                'request_id' => $event->getRequestId(),
                'stopped' => $event->isPropagationStopped(),
            ];
        });
        $dispatcher->listen(RequestHandled::class, static function (RequestHandled $event) use (&$events): void {
            $events[] = [
                'type' => 'handled',
                'status' => $event->getResponse()->getStatusCode(),
                'body' => (string) $event->getResponse()->getBody(),
                'route' => $event->getRoute(),
                'request_id' => $event->getRequestId(),
                'attribute_id' => $event->getRequest()->getAttribute('request_id'),
                'has_context' => $event->getRequest()->getAttribute(\Renesans\Http\Internal\RequestContext::class) !== null,
            ];
        });

        $server = $this->startEventServer($dispatcher);
        $server->setHandler(static fn (): ResponseInterface => new Response(200, ['Content-Type' => 'text/plain'], 'ok'));

        $response = $this->inCoroutine(fn (): TestResponse => $this->httpRequest(
            $server,
            'GET',
            '/hello?x=1',
            ['X-Request-Id' => 'req-h1'],
        ));

        self::assertSame(200, $response->status);
        self::assertSame('ok', $response->body);
        self::assertSame([
            [
                'type' => 'received',
                'method' => 'GET',
                'path' => '/hello',
                'route' => '/hello',
                'request_id' => 'req-h1',
                'stopped' => false,
            ],
            [
                'type' => 'handled',
                'status' => 200,
                'body' => 'ok',
                'route' => '/hello',
                'request_id' => 'req-h1',
                'attribute_id' => 'req-h1',
                'has_context' => false,
            ],
        ], $events);
        self::assertSame($dispatcher, $server->getEventDispatcher());
    }

    #[Test]
    public function publishesRequestFailedBeforeRequestHandledForHttp1Errors(): void
    {
        $dispatcher = new EventDispatcher();
        $events = [];
        $dispatcher->listen(RequestReceived::class, static function () use (&$events): void {
            $events[] = 'received';
        });
        $dispatcher->listen(RequestFailed::class, static function (RequestFailed $event) use (&$events): void {
            $events[] = [
                'type' => 'failed',
                'error' => $event->getError()->getMessage(),
                'response_status' => $event->getResponse()?->getStatusCode(),
                'response_body' => (string) $event->getResponse()?->getBody(),
                'route' => $event->getRoute(),
                'request_id' => $event->getRequestId(),
                'attribute_id' => $event->getRequest()->getAttribute('request_id'),
            ];
        });
        $dispatcher->listen(RequestHandled::class, static function (RequestHandled $event) use (&$events): void {
            $events[] = [
                'type' => 'handled',
                'status' => $event->getResponse()->getStatusCode(),
                'body' => (string) $event->getResponse()->getBody(),
                'route' => $event->getRoute(),
                'request_id' => $event->getRequestId(),
            ];
        });

        $router = new Router();
        $router->get('/boom', static function (): ResponseInterface {
            throw new RuntimeException('boom');
        });
        $server = $this->startEventServer($dispatcher);
        $server->setHandler($router);
        $server->setErrorHandler(static function (\Throwable $error): ResponseInterface {
            return new Response(503, ['Content-Type' => 'text/plain'], 'handled');
        });

        $response = $this->inCoroutine(fn (): TestResponse => $this->httpRequest(
            $server,
            'GET',
            '/boom',
            ['X-Request-Id' => 'req-error'],
        ));

        self::assertSame(503, $response->status);
        self::assertSame('handled', $response->body);
        self::assertFalse($response->hasHeader('X-Renesans-Error-Response'));
        self::assertSame([
            'received',
            [
                'type' => 'failed',
                'error' => 'boom',
                'response_status' => 503,
                'response_body' => 'handled',
                'route' => '/boom',
                'request_id' => 'req-error',
                'attribute_id' => 'req-error',
            ],
            [
                'type' => 'handled',
                'status' => 503,
                'body' => 'handled',
                'route' => '/boom',
                'request_id' => 'req-error',
            ],
        ], $events);
        self::assertSame(
            $dispatcher,
            $server->getEventDispatcher(),
        );
    }

    #[Test]
    public function publishesRequestEventsOncePerHttp2Stream(): void
    {
        $dispatcher = new EventDispatcher();
        $events = [];
        $dispatcher->listen(RequestReceived::class, static function (RequestReceived $event) use (&$events): void {
            $events[] = 'received:' . $event->getRequest()->getUri()->getPath();
        });
        $dispatcher->listen(RequestHandled::class, static function (RequestHandled $event) use (&$events): void {
            $events[] = 'handled:' . $event->getRequest()->getUri()->getPath()
                . ':' . $event->getResponse()->getStatusCode()
                . ':' . (string) $event->getResponse()->getBody();
        });

        $server = $this->startEventServer($dispatcher, new HttpServerOptions());
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $path = $request->getUri()->getPath();

            if ($path === '/slow') {
                delay(0.02);
            }

            return new Response(200, ['Content-Type' => 'text/plain'], $path . ':' . $request->getAttribute('request_id'));
        });

        $responses = $this->inCoroutine(function () use ($server): array {
            $transport = $this->connect($server->getAddress());
            $client = new Http2TestClient($transport, $server->getHost() . ':' . $server->getPort());
            $client->open();
            $slowId = $client->nextStreamId();
            $fastId = $client->nextStreamId();
            $client->sendRequest($slowId, 'GET', '/slow', ['x-request-id' => 'h2-slow']);
            $client->sendRequest($fastId, 'GET', '/fast', ['x-request-id' => 'h2-fast']);

            return $client->readResponses([$slowId, $fastId]);
        });

        self::assertSame(200, $responses[1]->status);
        self::assertSame('/slow:h2-slow', $responses[1]->body);
        self::assertSame(200, $responses[3]->status);
        self::assertSame('/fast:h2-fast', $responses[3]->body);
        self::assertCount(4, $events);
        self::assertSame(2, \count(\array_filter($events, static fn (string $entry): bool => \str_starts_with($entry, 'received:'))));
        self::assertSame(2, \count(\array_filter($events, static fn (string $entry): bool => \str_starts_with($entry, 'handled:'))));
        self::assertContains('received:/slow', $events);
        self::assertContains('received:/fast', $events);
        self::assertContains('handled:/slow:200:/slow:h2-slow', $events);
        self::assertContains('handled:/fast:200:/fast:h2-fast', $events);
    }

    #[Test]
    public function fastPathErrorHandlerAndHandledEventSeeRouteContext(): void
    {
        $captured = [];
        $router = new Router();
        $router->get('/fail/{id}', static function (): ResponseInterface {
            throw new RuntimeException('boom');
        });
        $router->get('/users/{id}', static fn (ServerRequestInterface $request): array => [
            'id' => $request->getAttribute('id'),
        ]);

        $server = $this->startHttpServer();
        $server->setHandler($router);
        $server->setErrorHandler(static function (\Throwable $error, ?ServerRequestInterface $request) use (&$captured): ResponseInterface {
            $captured = [
                $request?->getAttribute('_route'),
                $request?->getAttribute('_route_params'),
            ];

            return new Response(503, [], 'handled');
        });

        $this->inCoroutine(function () use ($server, &$captured): void {
            $errorResponse = $this->httpRequest($server, 'GET', '/fail/9');
            self::assertSame(503, $errorResponse->status);
            self::assertSame(['/fail/{id}', ['id' => '9']], $captured);
        });

        $eventDispatcher = new EventDispatcher();
        $handled = [];
        $eventDispatcher->listen(RequestHandled::class, static function (RequestHandled $event) use (&$handled): void {
            $handled[] = [
                'route' => $event->getRoute(),
                'id' => $event->getRequest()->getAttribute('id'),
                'route_params' => $event->getRequest()->getAttribute('_route_params'),
            ];
        });
        $eventServer = $this->startEventServer($eventDispatcher);
        $eventServer->setHandler($router);

        $this->inCoroutine(function () use ($eventServer): void {
            $response = $this->httpRequest($eventServer, 'GET', '/users/42');
            self::assertSame(200, $response->status);
        });

        self::assertSame([
            ['route' => '/users/{id}', 'id' => '42', 'route_params' => ['id' => '42']],
        ], $handled);
    }

    #[Test]
    public function serverWorksWithoutEventDispatcher(): void
    {
        $server = $this->startEventServer();
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'plain'));

        self::assertNull($server->getEventDispatcher());
        $response = $this->inCoroutine(fn (): TestResponse => $this->httpRequest($server, 'GET', '/plain'));
        self::assertSame(200, $response->status);
        self::assertSame('plain', $response->body);
    }
}
