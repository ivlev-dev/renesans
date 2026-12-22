<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

require_once __DIR__ . '/WebSocketTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;
use Renesans\Observability\Tracing\TracerProvider;
use Renesans\Observability\Tracing\TracingMiddleware;
use Renesans\RateLimit\InMemoryRateLimitStore;
use Renesans\RateLimit\RateLimitMiddleware;
use Renesans\RateLimit\RateLimitRule;
use Renesans\RateLimit\RateLimiter;
use Renesans\Security\SecurityHeadersMiddleware;
use Renesans\WebSocket\WebSocketConnection;

final class WebSocketMiddlewareIntegrationTest extends WebSocketTestCase
{
    #[Test]
    public function rateLimitMiddlewareRejectsBefore101AndConnectionIsNeverUpgraded(): void
    {
        [$http, $ws] = $this->createServer();
        $limiter = new RateLimiter(new InMemoryRateLimitStore(), static fn (): int => 120);
        $http->use(new RateLimitMiddleware($limiter, new RateLimitRule('ws-handshake', 1, 60)));

        $handshakeCalls = 0;
        $connections = 0;
        $ws->onHandshake(static function () use (&$handshakeCalls): ?ResponseInterface {
            $handshakeCalls++;

            return null;
        });
        $ws->onConnection(static function (WebSocketConnection $connection) use (&$connections): void {
            $connections++;

            while ($connection->receive() !== null) {
            }
        });
        $http->start();
        $host = $http->getHost() . ':' . $http->getPort();

        $this->inCoroutine(function () use ($http, $host, &$connections): void {
            $accepted = $this->connectRaw($http);
            $accepted->sendHandshake($host);
            $this->assertSame(101, $accepted->readHttpResponse(false)['status']);

            while ($connections === 0) {
                $this->loop->runOnce(\Time\Duration::fromMilliseconds(5));
            }

            $accepted->close();

            $rejected = $this->connectRaw($http);
            $rejected->sendHandshake($host, '/ws', null, ['X-Upgrade-Data' => 'should-not-pass']);
            $response = $rejected->readHttpResponse(true);
            $this->assertSame(429, $response['status']);
            $this->assertSame('Too Many Requests', $response['body']);
            $this->assertSame(['1'], $response['headers']['ratelimit-limit'] ?? null);
            $this->assertSame(['0'], $response['headers']['ratelimit-remaining'] ?? null);
            $this->assertSame(['60'], $response['headers']['retry-after'] ?? null);
            $this->assertSame(['close'], $response['headers']['connection'] ?? null);
            $this->assertSame('', $rejected->readEof());
            $rejected->close();
        });

        $this->waitFor(static function () use (&$connections): bool {
            return $connections === 1;
        });
        $this->assertSame(1, $handshakeCalls);
        $this->assertSame(1, $connections);
    }

    #[Test]
    public function middlewareRejectsOrModifiesHandshakeAndAddsHeadersTo101(): void
    {
        [$http, $ws] = $this->createServer();
        $tracer = (new TracerProvider())->getTracer();

        $http->use(static function (
            ServerRequestInterface $request,
            RequestHandlerInterface $next,
        ): ResponseInterface {
            $requestId = \trim($request->getHeaderLine('X-Request-Id'));

            if ($requestId === '') {
                $requestId = 'generated';
            }

            return $next->handle($request->withAttribute('request_id', $requestId))
                ->withHeader('X-Request-Id', $requestId);
        });
        $http->use(new TracingMiddleware($tracer));
        $http->use(new SecurityHeadersMiddleware());
        $http->use(static function (
            ServerRequestInterface $request,
            RequestHandlerInterface $next,
        ): ResponseInterface {
            if ($request->getHeaderLine('Authorization') !== 'Bearer good-token') {
                return new Response(401, ['Content-Type' => 'text/plain'], 'Unauthenticated');
            }

            return $next->handle($request->withAttribute('auth.user', 'alice'));
        });

        $handshakeCalls = 0;
        $seenHandshakeUser = null;
        $seenConnectionUser = null;
        $connections = 0;
        $ws->onHandshake(static function (ServerRequestInterface $request) use (&$handshakeCalls, &$seenHandshakeUser): ?ResponseInterface {
            $handshakeCalls++;
            $seenHandshakeUser = $request->getAttribute('auth.user');

            if ($request->getHeaderLine('X-Reject-Handshake') === '1') {
                return new Response(403, ['Content-Type' => 'text/plain'], 'Handshake Rejected');
            }

            return null;
        });
        $ws->onConnection(static function (WebSocketConnection $connection) use (&$connections, &$seenConnectionUser): void {
            $connections++;
            $request = $connection->getRequest();
            self::assertNotNull($request);
            $seenConnectionUser = $request->getAttribute('auth.user');

            while ($connection->receive() !== null) {
            }
        });
        $http->start();
        $host = $http->getHost() . ':' . $http->getPort();

        $this->inCoroutine(function () use ($http, $host, &$connections): void {
            $unauthorized = $this->connectRaw($http);
            $unauthorized->sendHandshake($host, '/ws', null, ['X-Request-Id' => 'req-unauth']);
            $response401 = $unauthorized->readHttpResponse(true);
            $this->assertSame(401, $response401['status']);
            $this->assertSame('Unauthenticated', $response401['body']);
            $this->assertSame(['req-unauth'], $response401['headers']['x-request-id'] ?? null);
            $this->assertSame(['nosniff'], $response401['headers']['x-content-type-options'] ?? null);
            $this->assertNotSame([], $response401['headers']['traceparent'] ?? []);
            $this->assertSame('', $unauthorized->readEof());
            $unauthorized->close();

            $hookRejected = $this->connectRaw($http);
            $hookRejected->sendHandshake($host, '/ws', null, [
                'Authorization' => 'Bearer good-token',
                'X-Reject-Handshake' => '1',
                'X-Request-Id' => 'req-hook',
            ]);
            $response403 = $hookRejected->readHttpResponse(true);
            $this->assertSame(403, $response403['status']);
            $this->assertSame('Handshake Rejected', $response403['body']);
            $this->assertSame(['req-hook'], $response403['headers']['x-request-id'] ?? null);
            $this->assertSame(['nosniff'], $response403['headers']['x-content-type-options'] ?? null);
            $this->assertSame(['close'], $response403['headers']['connection'] ?? null);
            $this->assertSame('', $hookRejected->readEof());
            $hookRejected->close();

            $accepted = $this->connectRaw($http);
            $accepted->sendHandshake($host, '/ws', null, [
                'Authorization' => 'Bearer good-token',
                'X-Request-Id' => 'req-ws',
            ]);
            $response101 = $accepted->readHttpResponse(false);
            $this->assertSame(101, $response101['status']);
            $this->assertSame(['websocket'], $response101['headers']['upgrade'] ?? null);
            $this->assertSame(['Upgrade'], $response101['headers']['connection'] ?? null);
            $this->assertSame(['req-ws'], $response101['headers']['x-request-id'] ?? null);
            $this->assertSame(['nosniff'], $response101['headers']['x-content-type-options'] ?? null);
            $this->assertSame(['DENY'], $response101['headers']['x-frame-options'] ?? null);
            $this->assertNotSame([], $response101['headers']['traceparent'] ?? []);

            while ($connections === 0) {
                $this->loop->runOnce(\Time\Duration::fromMilliseconds(5));
            }

            $accepted->close();
        });

        $this->waitFor(static function () use (&$connections): bool {
            return $connections === 1;
        });
        $this->assertSame(2, $handshakeCalls);
        $this->assertSame('alice', $seenHandshakeUser);
        $this->assertSame('alice', $seenConnectionUser);
    }
}
