<?php

declare(strict_types=1);

namespace Renesans\Session\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Cookie\CookieMiddleware;
use Renesans\Cookie\CookieParser;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\Session;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionMiddleware;
use Renesans\Session\SessionOptions;

final class SessionMiddlewareTest extends TestCase
{
    #[Test]
    public function itStartsSessionSavesDataAndSetsCookie(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $this->clock($now));
        $middleware = new SessionMiddleware($manager);
        $captured = null;

        $handler = $this->handler(function (ServerRequestInterface $request) use (&$captured): ResponseInterface {
            $session = SessionMiddleware::sessionFromRequest($request);
            self::assertNotNull($session);
            self::assertSame($session, $request->getAttribute(Session::class));
            $session->set('user', 42);
            $captured = $session;

            return new Response(200, ['Set-Cookie' => 'direct=1; Path=/']);
        });

        $response = $middleware->process(new ServerRequest('GET', 'https://example.com/'), $handler);
        $headers = $response->getHeader('Set-Cookie');

        self::assertInstanceOf(Session::class, $captured);
        self::assertCount(2, $headers);
        self::assertSame('direct=1; Path=/', $headers[0]);

        $cookie = (new CookieParser())->parseSetCookieHeader($headers[1]);
        self::assertNotNull($cookie);
        self::assertSame('renesans_session', $cookie->name);
        self::assertSame($captured->id(), $cookie->value);
        self::assertTrue($cookie->secure);
        self::assertTrue($cookie->httpOnly);
        self::assertSame('Lax', $cookie->sameSite->value);
        $stored = $store->read($captured->id());
        self::assertNotNull($stored);
        self::assertSame(42, $stored['data']['user']);
    }

    #[Test]
    public function itDoesNotAddCookieForExistingSessionWithoutRotation(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $this->clock($now));
        $middleware = new SessionMiddleware($manager);
        $session = $manager->start(new ServerRequest('GET', 'https://example.com/'));
        $session->set('counter', 1);
        $cookie = $manager->save($session);
        self::assertNotNull($cookie);
        $id = $session->id();

        $request = (new ServerRequest('GET', 'https://example.com/'))->withCookieParams(['renesans_session' => $id]);
        $now = 1100;
        $response = $middleware->process($request, $this->handler(function (ServerRequestInterface $request): ResponseInterface {
            $current = SessionMiddleware::sessionFromRequest($request);
            self::assertNotNull($current);
            $current->set('counter', 2);

            return new Response(200);
        }));

        self::assertSame([], $response->getHeader('Set-Cookie'));
        $stored = $store->read($id);
        self::assertNotNull($stored);
        self::assertSame(2, $stored['data']['counter']);
        self::assertSame(1100, $stored['lastActivityAt']);
    }

    #[Test]
    public function itDeletesCookieAndStoreWhenSessionDestroyed(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $this->clock($now));
        $middleware = new SessionMiddleware($manager);
        $session = $manager->start(new ServerRequest('GET', 'https://example.com/'));
        $session->set('user', 7);
        $cookie = $manager->save($session);
        self::assertNotNull($cookie);
        $id = $session->id();

        $request = (new ServerRequest('GET', 'https://example.com/'))->withCookieParams(['renesans_session' => $id]);
        $response = $middleware->process($request, $this->handler(function (ServerRequestInterface $request): ResponseInterface {
            $current = SessionMiddleware::sessionFromRequest($request);
            self::assertNotNull($current);
            $current->destroy();

            return new Response(200);
        }));

        $headers = $response->getHeader('Set-Cookie');

        self::assertCount(1, $headers);
        $deleted = (new CookieParser())->parseSetCookieHeader($headers[0]);
        self::assertNotNull($deleted);
        self::assertSame('renesans_session', $deleted->name);
        self::assertSame('', $deleted->value);
        self::assertSame(0, $deleted->maxAge);
        self::assertTrue($deleted->secure);
        self::assertNull($store->read($id));
    }

    #[Test]
    public function itSetsNewCookieAndDestroysOldSessionOnRegenerate(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $this->clock($now));
        $middleware = new SessionMiddleware($manager);
        $session = $manager->start(new ServerRequest('GET', 'https://example.com/'));
        $session->set('user', 7);
        $cookie = $manager->save($session);
        self::assertNotNull($cookie);
        $oldId = $session->id();

        $request = (new ServerRequest('GET', 'https://example.com/'))->withCookieParams(['renesans_session' => $oldId]);
        $newId = null;
        $response = $middleware->process($request, $this->handler(function (ServerRequestInterface $request) use (&$newId): ResponseInterface {
            $current = SessionMiddleware::sessionFromRequest($request);
            self::assertNotNull($current);
            $current->regenerate();
            $newId = $current->id();

            return new Response(200);
        }));

        $headers = $response->getHeader('Set-Cookie');

        self::assertCount(1, $headers);
        $parsed = (new CookieParser())->parseSetCookieHeader($headers[0]);
        self::assertNotNull($parsed);
        self::assertSame($newId, $parsed->value);
        self::assertNotSame($oldId, $parsed->value);
        self::assertNull($store->read($oldId));
        $stored = $store->read((string) $newId);
        self::assertNotNull($stored);
        self::assertSame(7, $stored['data']['user']);
    }

    #[Test]
    public function itDoesNotSaveOrSetCookieWhenHandlerThrows(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $this->clock($now));
        $middleware = new SessionMiddleware($manager);

        try {
            $middleware->process(
                new ServerRequest('GET', 'https://example.com/'),
                $this->handler(function (ServerRequestInterface $request): ResponseInterface {
                    $session = SessionMiddleware::sessionFromRequest($request);
                    self::assertNotNull($session);
                    $session->set('partial', 'value');

                    throw new \RuntimeException('Handler failed');
                }),
            );
            self::fail('Expected handler exception');
        } catch (\RuntimeException $error) {
            self::assertSame('Handler failed', $error->getMessage());
        }

        self::assertSame(0, $store->count());

        $session = $manager->start(new ServerRequest('GET', 'https://example.com/'));
        $session->set('saved', 'original');
        $cookie = $manager->save($session);
        self::assertNotNull($cookie);
        $savedAt = $store->read($session->id());

        $now = 1100;

        try {
            $middleware->process(
                (new ServerRequest('GET', 'https://example.com/'))->withCookieParams(['renesans_session' => $session->id()]),
                $this->handler(function (ServerRequestInterface $request): ResponseInterface {
                    $current = SessionMiddleware::sessionFromRequest($request);
                    self::assertNotNull($current);
                    $current->set('saved', 'partial');

                    throw new \RuntimeException('Handler failed');
                }),
            );
            self::fail('Expected handler exception');
        } catch (\RuntimeException) {
            self::addToAssertionCount(1);
        }

        self::assertSame($savedAt, $store->read($session->id()));
    }

    #[Test]
    public function itWorksWithCookieMiddlewareWithoutDuplicateCookie(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $this->clock($now));
        $sessionMiddleware = new SessionMiddleware($manager);
        $cookieMiddleware = new CookieMiddleware();
        $innerHandler = $this->handler(function (ServerRequestInterface $request): ResponseInterface {
            $session = SessionMiddleware::sessionFromRequest($request);
            self::assertNotNull($session);
            $session->set('user', 42);
            $jar = CookieMiddleware::jarFromRequest($request);
            self::assertNotNull($jar);
            $jar->set(new \Renesans\Cookie\Cookie('theme', 'dark'));

            return new Response(200);
        });
        $outerHandler = $this->handler(
            fn (ServerRequestInterface $request): ResponseInterface => $sessionMiddleware->process($request, $innerHandler),
        );

        $response = $cookieMiddleware->process(new ServerRequest('GET', 'https://example.com/'), $outerHandler);
        $headers = $response->getHeader('Set-Cookie');
        $names = [];

        foreach ($headers as $header) {
            $parsed = (new CookieParser())->parseSetCookieHeader($header);
            self::assertNotNull($parsed);
            $names[] = $parsed->name;
        }

        self::assertCount(2, $headers);
        self::assertContains('renesans_session', $names);
        self::assertContains('theme', $names);
        self::assertCount(1, array_filter($names, static fn (string $name): bool => $name === 'renesans_session'));
    }

    #[Test]
    public function itPersistsFlashAcrossRequests(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $this->clock($now));
        $middleware = new SessionMiddleware($manager);

        $first = $middleware->process(
            new ServerRequest('GET', 'https://example.com/'),
            $this->handler(function (ServerRequestInterface $request): ResponseInterface {
                $session = SessionMiddleware::sessionFromRequest($request);
                self::assertNotNull($session);
                $session->flash('notice', 'saved');

                return new Response(200);
            }),
        );
        $cookie = (new CookieParser())->parseSetCookieHeader($first->getHeader('Set-Cookie')[0]);
        self::assertNotNull($cookie);
        $id = $cookie->value;

        $seen = null;
        $second = $middleware->process(
            (new ServerRequest('GET', 'https://example.com/'))->withCookieParams(['renesans_session' => $id]),
            $this->handler(function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
                $session = SessionMiddleware::sessionFromRequest($request);
                self::assertNotNull($session);
                $seen = $session->getFlash('notice');

                return new Response(200);
            }),
        );

        self::assertSame('saved', $seen);
        self::assertSame([], $second->getHeader('Set-Cookie'));

        $third = $middleware->process(
            (new ServerRequest('GET', 'https://example.com/'))->withCookieParams(['renesans_session' => $id]),
            $this->handler(function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
                $session = SessionMiddleware::sessionFromRequest($request);
                self::assertNotNull($session);
                $seen = $session->getFlash('notice');

                return new Response(200);
            }),
        );

        self::assertNull($seen);
        self::assertSame([], $third->getHeader('Set-Cookie'));
    }

    #[Test]
    public function itPersistsCsrfTokenAcrossRequests(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $this->clock($now));
        $middleware = new SessionMiddleware($manager);
        $token = null;

        $first = $middleware->process(
            new ServerRequest('GET', 'https://example.com/'),
            $this->handler(function (ServerRequestInterface $request) use (&$token): ResponseInterface {
                $session = SessionMiddleware::sessionFromRequest($request);
                self::assertNotNull($session);
                $token = $session->csrfToken();

                return new Response(200);
            }),
        );
        $cookie = (new CookieParser())->parseSetCookieHeader($first->getHeader('Set-Cookie')[0]);
        self::assertNotNull($cookie);

        $valid = false;
        $middleware->process(
            (new ServerRequest('GET', 'https://example.com/'))->withCookieParams(['renesans_session' => $cookie->value]),
            $this->handler(function (ServerRequestInterface $request) use (&$token, &$valid): ResponseInterface {
                $session = SessionMiddleware::sessionFromRequest($request);
                self::assertNotNull($session);
                self::assertSame($token, $session->csrfToken());
                $valid = $session->validateCsrfToken($token);

                return new Response(200);
            }),
        );

        self::assertTrue($valid);
    }

    #[Test]
    public function itDoesNotSaveSessionForErrorBoundaryResponseAndStripsMarker(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $this->clock($now));
        $middleware = new SessionMiddleware($manager);

        $response = $middleware->process(
            new ServerRequest('GET', 'https://example.com/'),
            $this->handler(function (ServerRequestInterface $request): ResponseInterface {
                $session = SessionMiddleware::sessionFromRequest($request);
                self::assertNotNull($session);
                $session->set('partial', 'value');

                return new Response(
                    500,
                    ['X-Renesans-Error-Response' => '1', 'X-Error' => 'yes'],
                    'failed',
                );
            }),
        );

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('yes', $response->getHeaderLine('X-Error'));
        self::assertFalse($response->hasHeader('X-Renesans-Error-Response'));
        self::assertSame([], $response->getHeader('Set-Cookie'));
        self::assertSame(0, $store->count());
    }

    #[Test]
    public function itReturnsNullFromSessionFromRequestForMissingOrInvalidAttribute(): void
    {
        self::assertNull(SessionMiddleware::sessionFromRequest(new ServerRequest('GET', 'https://example.com/')));
        self::assertNull(
            SessionMiddleware::sessionFromRequest(
                (new ServerRequest('GET', 'https://example.com/'))->withAttribute(Session::class, 'invalid'),
            ),
        );
    }

    private function handler(\Closure $callable): RequestHandlerInterface
    {
        return new class ($callable) implements RequestHandlerInterface {
            public function __construct(private readonly \Closure $callable)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $result = ($this->callable)($request);

                if (!$result instanceof ResponseInterface) {
                    throw new \RuntimeException('Handler must return a response');
                }

                return $result;
            }
        };
    }

    private function clock(mixed &$now): \Closure
    {
        return static function () use (&$now): int {
            return (int) $now;
        };
    }
}
