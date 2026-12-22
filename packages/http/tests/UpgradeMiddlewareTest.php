<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Auth\AuthContext;
use Renesans\Auth\AuthManager;
use Renesans\Auth\AuthMiddleware;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\RequireAuthMiddleware;
use Renesans\Auth\SessionGuard;
use Renesans\Cookie\CookieMiddleware;
use Renesans\Csrf\CsrfMiddleware;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use Renesans\Http\RequestScopeInterface;
use Renesans\Http\UpgradeContext;
use Renesans\Http\UpgradeHandlerInterface;
use Renesans\Observability\Tracing\TracerProvider;
use Renesans\Observability\Tracing\TracingMiddleware;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\RateLimit\InMemoryRateLimitStore;
use Renesans\RateLimit\RateLimitMiddleware;
use Renesans\RateLimit\RateLimitRule;
use Renesans\RateLimit\RateLimiter;
use Renesans\Security\SecurityHeadersMiddleware;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\Session;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionMiddleware;
use Renesans\Session\SessionOptions;

require_once __DIR__ . '/HttpTestCase.php';

final class UpgradeMiddlewareTest extends HttpTestCase
{
    /**
     * @param array<string, string> $headers
     */
    private function handshake(string $host, array $headers = []): string
    {
        $request = "GET /ws HTTP/1.1\r\n"
            . "Host: $host\r\n"
            . "Connection: Upgrade\r\n"
            . "Upgrade: websocket\r\n"
            . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
            . "Sec-WebSocket-Version: 13\r\n";

        foreach ($headers as $name => $value) {
            $request .= $name . ': ' . $value . "\r\n";
        }

        return $request . "\r\n";
    }

    private function acceptedResponse(): ResponseInterface
    {
        return new Response(101, [
            'Upgrade' => 'websocket',
            'Connection' => 'Upgrade',
            'Sec-WebSocket-Accept' => 's3pPLMBiTxaQ9kYGzzhZRbK+xOo=',
        ]);
    }

    #[Test]
    public function rateLimitMiddlewareRejectsSecondUpgradeWith429Before101(): void
    {
        $server = $this->createHttpServer();
        $calls = 0;
        $limiter = new RateLimiter(new InMemoryRateLimitStore(), static fn (): int => 120);
        $server->use(new RateLimitMiddleware($limiter, new RateLimitRule('ws-handshake', 1, 60)));
        $server->onUpgrade('websocket', function (UpgradeContext $context) use (&$calls): void {
            $calls++;
            $context->accept($this->acceptedResponse());
        });
        $server->start();
        $host = $server->getHost() . ':' . $server->getPort();

        $this->inCoroutine(function () use ($server, $host): void {
            $first = $this->connect($server->getAddress());
            $first->write($this->handshake($host));
            $response = $first->readResponse();
            $this->assertSame(101, $response->status);
            $this->assertSame('', $first->readUntilEof());
            $first->close();

            $second = $this->connect($server->getAddress());
            $second->write($this->handshake($host) . 'SHOULD-NOT-BE-UPGRADED');
            $rejected = $second->readResponse();
            $this->assertSame(429, $rejected->status);
            $this->assertSame('Too Many Requests', $rejected->body);
            $this->assertSame('1', $rejected->getHeader('RateLimit-Limit'));
            $this->assertSame('0', $rejected->getHeader('RateLimit-Remaining'));
            $this->assertSame('60', $rejected->getHeader('Retry-After'));
            $connection = $rejected->getHeader('Connection');
            $this->assertNotNull($connection);
            $this->assertSame('close', \strtolower($connection));
            $this->assertSame('', $second->readUntilEof());
            $second->close();
        });

        $this->assertSame(1, $calls);
    }

    #[Test]
    public function authMiddlewareRejectsWith401Or403AndAcceptsWhenAttributeIsPresent(): void
    {
        $server = $this->createHttpServer();
        $handlerCalls = 0;
        $server->use(new class () implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                if ($request->getHeaderLine('Authorization') !== 'Bearer good-token') {
                    return new Response(401, ['Content-Type' => 'text/plain'], 'Unauthenticated');
                }

                if ($request->getHeaderLine('X-Role') !== 'admin') {
                    return new Response(403, ['Content-Type' => 'text/plain'], 'Forbidden');
                }

                return $handler->handle($request->withAttribute('auth.user', 'alice'));
            }
        });
        $server->onUpgrade('websocket', new class ($handlerCalls) implements UpgradeHandlerInterface {
            private int $calls;

            public function __construct(int &$calls)
            {
                $this->calls = &$calls;
            }

            public function handleUpgrade(ServerRequestInterface $request, UpgradeContext $context): ResponseInterface
            {
                $this->calls++;

                return new Response(101, [
                    'Upgrade' => 'websocket',
                    'Connection' => 'Upgrade',
                    'Sec-WebSocket-Accept' => 's3pPLMBiTxaQ9kYGzzhZRbK+xOo=',
                    'X-Auth-User' => (string) $request->getAttribute('auth.user'),
                ]);
            }
        });
        $server->start();
        $host = $server->getHost() . ':' . $server->getPort();

        $this->inCoroutine(function () use ($server, $host): void {
            $unauthenticated = $this->connect($server->getAddress());
            $unauthenticated->write($this->handshake($host));
            $response401 = $unauthenticated->readResponse();
            $this->assertSame(401, $response401->status);
            $this->assertSame('Unauthenticated', $response401->body);
            $connection = $response401->getHeader('Connection');
            $this->assertNotNull($connection);
            $this->assertSame('close', \strtolower($connection));
            $this->assertSame('', $unauthenticated->readUntilEof());
            $unauthenticated->close();

            $forbidden = $this->connect($server->getAddress());
            $forbidden->write($this->handshake($host, ['Authorization' => 'Bearer good-token']));
            $response403 = $forbidden->readResponse();
            $this->assertSame(403, $response403->status);
            $this->assertSame('Forbidden', $response403->body);
            $this->assertSame('', $forbidden->readUntilEof());
            $forbidden->close();

            $allowed = $this->connect($server->getAddress());
            $allowed->write($this->handshake($host, [
                'Authorization' => 'Bearer good-token',
                'X-Role' => 'admin',
            ]));
            $response101 = $allowed->readResponse();
            $this->assertSame(101, $response101->status);
            $this->assertSame('alice', $response101->getHeader('X-Auth-User'));
            $this->assertSame('', $allowed->readUntilEof());
            $allowed->close();
        });

        $this->assertSame(1, $handlerCalls);
    }

    #[Test]
    public function securityHeadersRequestIdAndTracingAreAppliedTo101AndRejections(): void
    {
        $tracer = (new TracerProvider())->getTracer();
        $server = $this->createHttpServer();
        $requestIdMiddleware = static function (
            ServerRequestInterface $request,
            RequestHandlerInterface $next,
        ): ResponseInterface {
            $requestId = \trim($request->getHeaderLine('X-Request-Id'));

            if ($requestId === '') {
                $requestId = 'generated';
            }

            $response = $next->handle($request->withAttribute('request_id', $requestId));

            return $response->withHeader('X-Request-Id', $requestId);
        };
        $rejectMiddleware = static function (
            ServerRequestInterface $request,
            RequestHandlerInterface $next,
        ): ResponseInterface {
            if ($request->getHeaderLine('X-Deny') === '1') {
                return new Response(403, ['Content-Type' => 'text/plain'], 'Denied');
            }

            return $next->handle($request);
        };

        $server->use($requestIdMiddleware);
        $server->use(new TracingMiddleware($tracer));
        $server->use(new SecurityHeadersMiddleware());
        $server->use($rejectMiddleware);
        $server->onUpgrade('websocket', function (UpgradeContext $context): void {
            $context->accept($this->acceptedResponse());
        });
        $server->start();
        $host = $server->getHost() . ':' . $server->getPort();

        $this->inCoroutine(function () use ($server, $host): void {
            $accepted = $this->connect($server->getAddress());
            $accepted->write($this->handshake($host, ['X-Request-Id' => 'req-upgrade-1']));
            $response = $accepted->readResponse();
            $this->assertSame(101, $response->status);
            $this->assertSame('req-upgrade-1', $response->getHeader('X-Request-Id'));
            $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
            $this->assertSame('DENY', $response->getHeader('X-Frame-Options'));
            $this->assertSame('strict-origin-when-cross-origin', $response->getHeader('Referrer-Policy'));
            $this->assertNotSame('', $response->getHeader('traceparent'));
            $this->assertSame('', $accepted->readUntilEof());
            $accepted->close();

            $rejected = $this->connect($server->getAddress());
            $rejected->write($this->handshake($host, [
                'X-Request-Id' => 'req-upgrade-2',
                'X-Deny' => '1',
            ]));
            $denied = $rejected->readResponse();
            $this->assertSame(403, $denied->status);
            $this->assertSame('Denied', $denied->body);
            $this->assertSame('req-upgrade-2', $denied->getHeader('X-Request-Id'));
            $this->assertSame('nosniff', $denied->getHeader('X-Content-Type-Options'));
            $this->assertNotSame('', $denied->getHeader('traceparent'));
            $this->assertSame('', $rejected->readUntilEof());
            $rejected->close();
        });
    }

    #[Test]
    public function middlewareCanModifyRequestSeenByLegacyUpgradeHandler(): void
    {
        $server = $this->createHttpServer();
        $server->use(static function (
            ServerRequestInterface $request,
            RequestHandlerInterface $next,
        ): ResponseInterface {
            if ($request->getHeaderLine('X-Allow') !== '1') {
                return new Response(403, ['Content-Type' => 'text/plain'], 'Denied');
            }

            return $next->handle(
                $request
                    ->withHeader('X-Injected', 'yes')
                    ->withAttribute('upgrade.marker', 'bob'),
            );
        });

        $captured = [];
        $server->onUpgrade('websocket', static function (UpgradeContext $context) use (&$captured): void {
            $request = $context->getRequest();
            $captured = [
                'header' => $request->getHeaderLine('X-Injected'),
                'attribute' => $request->getAttribute('upgrade.marker'),
            ];
            $context->accept(new Response(101, [
                'Upgrade' => 'websocket',
                'Connection' => 'Upgrade',
                'Sec-WebSocket-Accept' => 'test',
                'X-Marker' => (string) $request->getAttribute('upgrade.marker'),
            ]));
        });
        $server->start();
        $host = $server->getHost() . ':' . $server->getPort();

        $this->inCoroutine(function () use ($server, $host): void {
            $denied = $this->connect($server->getAddress());
            $denied->write($this->handshake($host));
            $response = $denied->readResponse();
            $this->assertSame(403, $response->status);
            $this->assertSame('', $denied->readUntilEof());
            $denied->close();

            $allowed = $this->connect($server->getAddress());
            $allowed->write($this->handshake($host, ['X-Allow' => '1']));
            $accepted = $allowed->readResponse();
            $this->assertSame(101, $accepted->status);
            $this->assertSame('bob', $accepted->getHeader('X-Marker'));
            $this->assertSame('', $allowed->readUntilEof());
            $allowed->close();
        });

        $this->assertSame(['header' => 'yes', 'attribute' => 'bob'], $captured);
    }

    #[Test]
    public function sessionAndCsrfMiddlewareAllowGetHandshakeAndPersistSession(): void
    {
        $server = $this->createHttpServer();
        $store = new InMemorySessionStore();
        $sessionMiddleware = new SessionMiddleware(new SessionManager(
            $store,
            new SessionOptions(secure: false, gcProbability: 0),
        ));
        $server->use(new CookieMiddleware());
        $server->use($sessionMiddleware);
        $server->use(new CsrfMiddleware());

        $seen = [];
        $server->onUpgrade('websocket', new class ($seen) implements UpgradeHandlerInterface {
            /** @var array<string, mixed> */
            private array $seen;

            /** @param array<string, mixed> $seen */
            public function __construct(array &$seen)
            {
                $this->seen = &$seen;
            }

            public function handleUpgrade(ServerRequestInterface $request, UpgradeContext $context): ResponseInterface
            {
                $session = SessionMiddleware::sessionFromRequest($request);
                $this->seen = [
                    'session' => $session instanceof Session,
                    'csrf' => CsrfMiddleware::tokenFromRequest($request) !== null,
                ];
                $session?->set('upgraded', true);

                return new Response(101, [
                    'Upgrade' => 'websocket',
                    'Connection' => 'Upgrade',
                    'Sec-WebSocket-Accept' => 's3pPLMBiTxaQ9kYGzzhZRbK+xOo=',
                ]);
            }
        });
        $server->start();
        $host = $server->getHost() . ':' . $server->getPort();

        $this->inCoroutine(function () use ($server, $host): void {
            $client = $this->connect($server->getAddress());
            $client->write($this->handshake($host));
            $response = $client->readResponse();
            $this->assertSame(101, $response->status);
            $cookies = $response->getHeaderValues('Set-Cookie');
            $this->assertCount(1, $cookies);
            $this->assertStringStartsWith('renesans_session=', $cookies[0]);
            $this->assertSame('', $client->readUntilEof());
            $client->close();
        });

        $this->assertSame(['session' => true, 'csrf' => true], $seen);
        $this->assertSame(1, $store->count());
    }

    #[Test]
    public function authStackRejectsGuestHandshakeAndAcceptsAuthenticatedSession(): void
    {
        $sessionId = \str_repeat('a', 64);
        $clock = static fn (): int => 1000;
        $store = new InMemorySessionStore($clock);
        $persisted = new Session($sessionId, ['auth.user_id' => 'u-1'], 1000, 1000, [], null, true, $clock);
        $store->write($sessionId, $persisted->toStorage(), 3600);

        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('u-1', null, ['admin'], ['posts.update']));
        $hasher = new PasswordHasher(new PasswordHasherOptions(
            memoryCost: 1024,
            timeCost: 1,
            threads: 1,
            bcryptCost: 4,
        ));
        $authManager = new AuthManager(
            new SessionGuard($provider),
            new PasswordAuthenticator($provider, $hasher),
        );
        $sessionOptions = new SessionOptions(secure: false, gcProbability: 0);
        $sessionMiddleware = new SessionMiddleware(new SessionManager($store, $sessionOptions, $clock));

        $server = $this->createHttpServer();
        $server->use(new CookieMiddleware());
        $server->use($sessionMiddleware);
        $server->use(new AuthMiddleware($authManager));
        $server->use(new RequireAuthMiddleware());
        $server->onUpgrade('websocket', new class () implements UpgradeHandlerInterface {
            public function handleUpgrade(ServerRequestInterface $request, UpgradeContext $context): ResponseInterface
            {
                $auth = $request->getAttribute(AuthContext::class);

                return new Response(101, [
                    'Upgrade' => 'websocket',
                    'Connection' => 'Upgrade',
                    'Sec-WebSocket-Accept' => 's3pPLMBiTxaQ9kYGzzhZRbK+xOo=',
                    'X-Auth-Id' => $auth instanceof AuthContext ? (string) $auth->id() : '',
                ]);
            }
        });
        $server->start();
        $host = $server->getHost() . ':' . $server->getPort();

        $this->inCoroutine(function () use ($server, $host, $sessionId): void {
            $guest = $this->connect($server->getAddress());
            $guest->write($this->handshake($host));
            $unauthenticated = $guest->readResponse();
            $this->assertSame(401, $unauthenticated->status);
            $this->assertSame('Unauthenticated', $unauthenticated->body);
            $this->assertSame('', $guest->readUntilEof());
            $guest->close();

            $authenticated = $this->connect($server->getAddress());
            $authenticated->write($this->handshake($host, ['Cookie' => 'renesans_session=' . $sessionId]));
            $accepted = $authenticated->readResponse();
            $this->assertSame(101, $accepted->status);
            $this->assertSame('u-1', $accepted->getHeader('X-Auth-Id'));
            $this->assertSame('', $authenticated->readUntilEof());
            $authenticated->close();
        });
    }

    #[Test]
    public function requestScopeWrapsUpgradeMiddlewareAndReleasesAfterRejection(): void
    {
        $scope = new class () implements RequestScopeInterface {
            public int $runs = 0;

            public int $active = 0;

            public int $maxActive = 0;

            public function run(callable $callback): mixed
            {
                $this->runs++;
                $this->active++;
                $this->maxActive = \max($this->maxActive, $this->active);

                try {
                    return $callback();
                } finally {
                    $this->active--;
                }
            }
        };

        $server = $this->createHttpServer();
        $server->setRequestScope($scope);
        $observed = [];
        $server->use(static function (
            ServerRequestInterface $request,
            RequestHandlerInterface $next,
        ) use ($scope, &$observed): ResponseInterface {
            $observed['middleware'] = $scope->active;

            if ($request->getHeaderLine('X-Deny') === '1') {
                return new Response(403, ['Content-Type' => 'text/plain'], 'Denied');
            }

            return $next->handle($request);
        });
        $server->onUpgrade('websocket', static function (UpgradeContext $context) use ($scope, &$observed): void {
            $observed['handler'] = $scope->active;
            $context->accept(new Response(101, [
                'Upgrade' => 'websocket',
                'Connection' => 'Upgrade',
                'Sec-WebSocket-Accept' => 'test',
            ]));
        });
        $server->start();
        $host = $server->getHost() . ':' . $server->getPort();

        $this->inCoroutine(function () use ($server, $host): void {
            $accepted = $this->connect($server->getAddress());
            $accepted->write($this->handshake($host));
            $this->assertSame(101, $accepted->readResponse()->status);
            $this->assertSame('', $accepted->readUntilEof());
            $accepted->close();

            $rejected = $this->connect($server->getAddress());
            $rejected->write($this->handshake($host, ['X-Deny' => '1']));
            $this->assertSame(403, $rejected->readResponse()->status);
            $this->assertSame('', $rejected->readUntilEof());
            $rejected->close();
        });

        $this->assertSame(2, $scope->runs);
        $this->assertSame(1, $scope->maxActive);
        $this->assertSame(0, $scope->active);
        $this->assertSame(['middleware' => 1, 'handler' => 1], $observed);
    }
}
