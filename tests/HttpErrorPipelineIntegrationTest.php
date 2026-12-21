<?php

declare(strict_types=1);

namespace Renesans\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Auth\AuthContext;
use Renesans\Auth\AuthManager;
use Renesans\Auth\AuthMiddleware;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\SessionGuard;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieMiddleware;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use Renesans\Http\Router;
use Renesans\Http\Tests\TestHttpClient;
use Renesans\Observability\Tracing\Span;
use Renesans\Observability\Tracing\SpanProcessorInterface;
use Renesans\Observability\Tracing\SpanStatus;
use Renesans\Observability\Tracing\TracerProvider;
use Renesans\Observability\Tracing\TracingMiddleware;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\Security\SecurityHeadersMiddleware;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\Session;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionMiddleware;
use Renesans\Session\SessionOptions;
use RuntimeException;
use Time\Duration;

use function Renesans\Coroutine\async;

final class HttpErrorPipelineIntegrationTest extends TestCase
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
    public function errorResponsePassesThroughSecuritySessionAuthRequestIdAndTracingMiddleware(): void
    {
        $loop = new EventLoop();
        Loop::set($loop);
        $server = new HttpServer('127.0.0.1:0', null, $loop);
        $store = new InMemorySessionStore();
        $sessionMiddleware = new SessionMiddleware(new SessionManager(
            $store,
            new SessionOptions(secure: false, gcProbability: 0),
        ));
        $provider = new InMemoryUserProvider();
        $hasher = new PasswordHasher(new PasswordHasherOptions(
            memoryCost: 1024,
            timeCost: 1,
            threads: 1,
            bcryptCost: 4,
        ));
        $authMiddleware = new AuthMiddleware(new AuthManager(
            new SessionGuard($provider),
            new PasswordAuthenticator($provider, $hasher),
        ));
        $processor = new class () implements SpanProcessorInterface {
            /** @var list<Span> */
            public array $spans = [];

            public function onEnd(Span $span): void
            {
                $this->spans[] = $span;
            }

            public function forceFlush(): bool
            {
                return true;
            }

            public function shutdown(): void
            {
            }
        };
        $tracer = (new TracerProvider(processors: [$processor]))->getTracer();

        $server->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
            $requestId = trim($request->getHeaderLine('X-Request-Id'));

            if ($requestId === '') {
                $requestId = 'req-generated';
            }

            $response = $next->handle($request->withAttribute('request_id', $requestId));

            return $response->withHeader('X-Request-Id', $requestId);
        });
        $server->use(new TracingMiddleware($tracer));
        $server->use(new SecurityHeadersMiddleware());
        $server->use(new CookieMiddleware());
        $server->use($sessionMiddleware);
        $server->use($authMiddleware);

        $router = new Router();
        $router->get('/boom', static function (ServerRequestInterface $request): ResponseInterface {
            $session = SessionMiddleware::sessionFromRequest($request);
            $session?->set('partial', 'value');
            $jar = CookieMiddleware::jarFromRequest($request);
            $jar?->set(new Cookie('handled', '1'));

            throw new RuntimeException('boom');
        });
        $server->setHandler($router);

        $captured = [];
        $server->setErrorHandler(static function (\Throwable $error, ?ServerRequestInterface $request) use (&$captured): ResponseInterface {
            $captured = [
                'message' => $error->getMessage(),
                'route' => $request?->getAttribute('_route'),
                'request_id' => $request?->getAttribute('request_id'),
                'session' => $request?->getAttribute(Session::class) instanceof Session,
                'auth_context' => $request?->getAttribute(AuthContext::class) instanceof AuthContext,
                'span' => $request?->getAttribute(Span::class) instanceof Span,
            ];

            return new Response(503, ['Content-Type' => 'text/plain'], 'handled');
        });

        $server->start();

        try {
            $response = $this->runLoop($loop, function () use ($server): \Renesans\Http\Tests\TestResponse {
                $errno = 0;
                $errstr = '';
                $stream = @\stream_socket_client('tcp://' . $server->getAddress(), $errno, $errstr, 2.0);
                self::assertIsResource($stream, "Failed to connect: {$errstr} ({$errno})");
                $client = new TestHttpClient($stream);
                $host = $server->getHost() . ':' . $server->getPort();
                $client->write(
                    "GET /boom HTTP/1.1\r\nHost: $host\r\nX-Request-Id: req-42\r\nConnection: close\r\n\r\n",
                );
                $result = $client->readResponse();
                $client->close();

                return $result;
            });

            self::assertSame(503, $response->status);
            self::assertSame('handled', $response->body);
            self::assertSame('req-42', $response->getHeader('X-Request-Id'));
            self::assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
            self::assertNotSame('', $response->getHeader('traceparent'));
            self::assertFalse($response->hasHeader('X-Renesans-Error-Response'));

            $cookies = $response->getHeaderValues('Set-Cookie');
            $hasHandledCookie = false;
            $hasSessionCookie = false;

            foreach ($cookies as $cookie) {
                if (\str_starts_with($cookie, 'handled=1')) {
                    $hasHandledCookie = true;
                }

                if (\str_starts_with($cookie, 'renesans_session=')) {
                    $hasSessionCookie = true;
                }
            }

            self::assertTrue($hasHandledCookie);
            self::assertFalse($hasSessionCookie);
            self::assertSame(0, $store->count());
            self::assertSame([
                'message' => 'boom',
                'route' => '/boom',
                'request_id' => 'req-42',
                'session' => true,
                'auth_context' => true,
                'span' => true,
            ], $captured);

            self::assertCount(1, $processor->spans);
            $span = $processor->spans[0];
            self::assertSame(SpanStatus::Error, $span->getStatus());
            self::assertSame('HTTP 503', $span->getStatusDescription());
            self::assertSame(503, $span->getAttribute('http.status_code'));
            self::assertSame('/boom', $span->getAttribute('http.route'));
            self::assertTrue($span->isEnded());
        } finally {
            $server->stop(0.0);
        }
    }
}
