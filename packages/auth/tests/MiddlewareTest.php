<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\AuthContext;
use Renesans\Auth\AuthException;
use Renesans\Auth\AuthManager;
use Renesans\Auth\AuthMiddleware;
use Renesans\Auth\Gate;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryRememberTokenStore;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\RememberMeManager;
use Renesans\Auth\RememberMeOptions;
use Renesans\Auth\RequireAbilityMiddleware;
use Renesans\Auth\RequireAuthMiddleware;
use Renesans\Auth\RequireRoleMiddleware;
use Renesans\Auth\SessionGuard;
use Renesans\Auth\Tests\Support\AuthTestSupport;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieJar;
use Renesans\Cookie\CookieMiddleware;
use Renesans\Cookie\CookieParser;
use Renesans\Cookie\SameSite;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\Session;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionMiddleware;
use Renesans\Session\SessionOptions;

final class MiddlewareTest extends TestCase
{
    use AuthTestSupport;

    private function manager(GenericUser $user = new GenericUser('u-1', null, ['admin'], ['posts.update'])): AuthManager
    {
        $provider = new InMemoryUserProvider();
        $provider->add($user);

        return new AuthManager(
            new SessionGuard($provider),
            new PasswordAuthenticator($provider, $this->fastHasher()),
        );
    }

    #[Test]
    public function authMiddlewareCreatesJarAndContextAndAppliesCookies(): void
    {
        $manager = $this->manager();
        $middleware = new AuthMiddleware($manager);
        $capturedContext = null;
        $capturedJar = null;
        $handler = $this->handler(function (ServerRequestInterface $request) use (&$capturedContext, &$capturedJar): ResponseInterface {
            $capturedContext = AuthMiddleware::contextFromRequest($request);
            $capturedJar = CookieMiddleware::jarFromRequest($request);
            self::assertNotNull($capturedJar);
            self::assertSame($capturedContext, $request->getAttribute(AuthContext::class));
            $capturedJar->set(new Cookie('handled', '1'));

            return new Response(200, ['Set-Cookie' => 'direct=0; Path=/'], 'ok');
        });
        $session = new Session('sess');
        $session->set('auth.user_id', 'u-1');
        $request = (new ServerRequest('GET', 'https://example.com/'))->withAttribute(Session::class, $session);

        $response = $middleware->process($request, $handler);

        self::assertInstanceOf(AuthContext::class, $capturedContext);
        self::assertTrue($capturedContext->isAuthenticated());
        self::assertSame('u-1', $capturedContext->id());
        self::assertInstanceOf(CookieJar::class, $capturedJar);
        self::assertSame(['direct=0; Path=/', 'handled=1; Path=/; Secure; HttpOnly; SameSite=Lax'], $response->getHeader('Set-Cookie'));
        self::assertSame('ok', (string) $response->getBody());
    }

    #[Test]
    public function authMiddlewareReusesExistingJarAndCachesContext(): void
    {
        $manager = $this->manager();
        $middleware = new AuthMiddleware($manager);
        $jar = new CookieJar();
        $session = new Session('sess');
        $session->set('auth.user_id', 'u-1');
        $request = (new ServerRequest('GET', 'https://example.com/'))
            ->withAttribute(Session::class, $session)
            ->withAttribute(CookieJar::class, $jar);
        $capturedContext = null;

        $response = $middleware->process($request, $this->handler(function (ServerRequestInterface $request) use (&$capturedContext, $jar, $manager): ResponseInterface {
            self::assertSame($jar, CookieMiddleware::jarFromRequest($request));
            $capturedContext = AuthMiddleware::contextFromRequest($request);
            self::assertNotNull($capturedContext);
            self::assertSame($capturedContext, $manager->context($request));
            self::assertSame('u-1', $manager->user($request)?->getAuthIdentifier());
            $jar->set(new Cookie('a', 'b'));

            return new Response(200);
        }));

        self::assertInstanceOf(AuthContext::class, $capturedContext);
        self::assertSame(['a=b; Path=/; Secure; HttpOnly; SameSite=Lax'], $response->getHeader('Set-Cookie'));
    }

    #[Test]
    public function authMiddlewareWorksWithSessionMiddlewareAndRememberMe(): void
    {
        $now = 1000;
        $clock = $this->clock($now);
        $hasher = $this->fastHasher();
        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('u-1', $hasher->hash('Secret123')), ['email' => 'alice@example.com']);
        $sessionStore = new InMemorySessionStore($clock);
        $sessionManager = new SessionManager(
            $sessionStore,
            new SessionOptions(secure: false, gcProbability: 0),
            $clock,
        );
        $rememberStore = new InMemoryRememberTokenStore();
        $rememberMe = new RememberMeManager(
            $rememberStore,
            $provider,
            new RememberMeOptions(secure: false, lifetime: 3600),
            $clock,
        );
        $manager = new AuthManager(
            new SessionGuard($provider),
            new PasswordAuthenticator($provider, $hasher),
            null,
            $rememberMe,
            new Gate(),
        );
        $sessionMiddleware = new SessionMiddleware($sessionManager);
        $authMiddleware = new AuthMiddleware($manager);
        $loginHandler = $this->handler(function (ServerRequestInterface $request) use ($manager): ResponseInterface {
            $user = $manager->attempt($request, [
                'email' => 'alice@example.com',
                'password' => 'Secret123',
            ], true);
            self::assertNotNull($user);
            self::assertSame('u-1', SessionMiddleware::sessionFromRequest($request)?->get('auth.user_id'));

            return new Response(200, [], 'logged-in');
        });

        $response = $sessionMiddleware->process(
            new ServerRequest('POST', 'https://example.com/login'),
            $this->handler(static fn (ServerRequestInterface $request): ResponseInterface => $authMiddleware->process($request, $loginHandler)),
        );

        $cookies = [];
        foreach ($response->getHeader('Set-Cookie') as $header) {
            $parsed = (new CookieParser())->parseSetCookieHeader($header);
            self::assertNotNull($parsed);
            $cookies[$parsed->name] = $parsed;
        }

        self::assertArrayHasKey('renesans_session', $cookies);
        self::assertArrayHasKey('renesans_remember', $cookies);
        self::assertStringContainsString(':', $cookies['renesans_remember']->value);
        $sessionId = $cookies['renesans_session']->value;
        $rememberValue = $cookies['renesans_remember']->value;
        self::assertNotNull($sessionStore->read($sessionId));

        $logoutRequest = new ServerRequest('POST', 'https://example.com/logout');
        $logoutRequest = $logoutRequest->withCookieParams([
            'renesans_session' => $sessionId,
            'renesans_remember' => $rememberValue,
        ]);
        $logoutHandler = $this->handler(function (ServerRequestInterface $request) use ($manager): ResponseInterface {
            $manager->logout($request);

            return new Response(200, [], 'logged-out');
        });

        $logoutResponse = $sessionMiddleware->process(
            $logoutRequest,
            $this->handler(static fn (ServerRequestInterface $request): ResponseInterface => $authMiddleware->process($request, $logoutHandler)),
        );
        $logoutCookies = [];
        foreach ($logoutResponse->getHeader('Set-Cookie') as $header) {
            $parsed = (new CookieParser())->parseSetCookieHeader($header);
            self::assertNotNull($parsed);
            $logoutCookies[$parsed->name] = $parsed;
        }

        self::assertArrayHasKey('renesans_remember', $logoutCookies);
        self::assertTrue($logoutCookies['renesans_remember']->isDeleted());
        self::assertSame(0, $rememberStore->count());
    }

    #[Test]
    public function requireAuthReturns401ForGuestAndMissingContext(): void
    {
        $middleware = new RequireAuthMiddleware();
        $handler = $this->handler(static fn (): ResponseInterface => new Response(200, [], 'secret'));

        $response = $middleware->process(new ServerRequest('GET', 'https://example.com/'), $handler);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Unauthenticated', (string) $response->getBody());

        $guest = (new ServerRequest('GET', 'https://example.com/'))
            ->withAttribute(AuthContext::class, new AuthContext(null, 'session', new Gate()));
        $guestResponse = $middleware->process($guest, $handler);
        self::assertSame(401, $guestResponse->getStatusCode());
    }

    #[Test]
    public function requireAuthAllowsAuthenticatedAndSupportsCustomResponses(): void
    {
        $user = new GenericUser('u-1');
        $context = new AuthContext($user, 'session', new Gate());
        $request = (new ServerRequest('GET', 'https://example.com/'))->withAttribute(AuthContext::class, $context);
        $middleware = new RequireAuthMiddleware();
        $handler = $this->handler(static fn (): ResponseInterface => new Response(200, [], 'secret'));

        $response = $middleware->process($request, $handler);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('secret', (string) $response->getBody());

        $called = false;
        $custom = new RequireAuthMiddleware(static function (ServerRequestInterface $request) use (&$called): ResponseInterface {
            $called = true;

            return new Response(418, [], 'redirect:' . $request->getUri()->getPath());
        });
        $customResponse = $custom->process(new ServerRequest('GET', 'https://example.com/login'), $handler);
        self::assertTrue($called);
        self::assertSame(418, $customResponse->getStatusCode());
        self::assertSame('redirect:/login', (string) $customResponse->getBody());

        $fixed = new Response(302, ['Location' => '/login']);
        $fixedResponse = (new RequireAuthMiddleware($fixed))->process(new ServerRequest('GET', 'https://example.com/'), $handler);
        self::assertSame(302, $fixedResponse->getStatusCode());
        self::assertSame(['/login'], $fixedResponse->getHeader('Location'));
    }

    #[Test]
    public function requireAuthRejectsInvalidCustomHandlerReturn(): void
    {
        $middleware = new RequireAuthMiddleware(static fn (): string => 'invalid');

        $this->expectException(AuthException::class);
        $middleware->process(new ServerRequest('GET', 'https://example.com/'), $this->handler(static fn (): ResponseInterface => new Response(200)));
    }

    #[Test]
    public function requireAbilityHandlesGuestForbiddenAndAllowed(): void
    {
        $gate = new Gate();
        $gate->define('posts.update', static fn ($user, string $id = ''): bool => $id === '1' && $user->getAuthIdentifier() === 'u-1');
        $middleware = new RequireAbilityMiddleware('posts.update', arguments: ['1']);
        $handler = $this->handler(static fn (): ResponseInterface => new Response(200, [], 'allowed'));

        $guestResponse = $middleware->process(new ServerRequest('GET', 'https://example.com/'), $handler);
        self::assertSame(401, $guestResponse->getStatusCode());
        self::assertSame('Unauthenticated', (string) $guestResponse->getBody());

        $forbidden = (new ServerRequest('GET', 'https://example.com/'))->withAttribute(
            AuthContext::class,
            new AuthContext(new GenericUser('u-2'), 'session', $gate),
        );
        $forbiddenResponse = $middleware->process($forbidden, $handler);
        self::assertSame(403, $forbiddenResponse->getStatusCode());
        self::assertSame('Forbidden', (string) $forbiddenResponse->getBody());

        $allowed = (new ServerRequest('GET', 'https://example.com/'))->withAttribute(
            AuthContext::class,
            new AuthContext(new GenericUser('u-1'), 'session', $gate),
        );
        $allowedResponse = $middleware->process($allowed, $handler);
        self::assertSame(200, $allowedResponse->getStatusCode());
        self::assertSame('allowed', (string) $allowedResponse->getBody());

        $permissionGate = new Gate();
        $permissionContext = new AuthContext(new GenericUser('u-3', null, [], ['posts.update']), 'session', $permissionGate);
        $permissionRequest = (new ServerRequest('GET', 'https://example.com/'))->withAttribute(AuthContext::class, $permissionContext);
        self::assertSame(200, (new RequireAbilityMiddleware('posts.update'))->process($permissionRequest, $handler)->getStatusCode());
        $permissionDeniedByCallback = (new ServerRequest('GET', 'https://example.com/'))->withAttribute(AuthContext::class, $permissionContext);
        self::assertSame(403, (new RequireAbilityMiddleware('posts.update'))->process(
            $permissionDeniedByCallback->withAttribute(
                AuthContext::class,
                new AuthContext(new GenericUser('u-3', null, [], ['posts.update']), 'session', $gate),
            ),
            $handler,
        )->getStatusCode());
        self::assertSame(403, (new RequireAbilityMiddleware('posts.update', arguments: ['2']))->process($allowed, $handler)->getStatusCode());
    }

    #[Test]
    public function requireAbilitySupportsCustomCallbacksAndResponse(): void
    {
        $middleware = new RequireAbilityMiddleware(
            'posts.delete',
            static fn (): ResponseInterface => new Response(401, [], 'custom-unauth'),
            static fn (): ResponseInterface => new Response(403, [], 'custom-forbidden'),
        );
        $handler = $this->handler(static fn (): ResponseInterface => new Response(200));

        self::assertSame('custom-unauth', (string) $middleware->process(new ServerRequest('GET', 'https://example.com/'), $handler)->getBody());

        $request = (new ServerRequest('GET', 'https://example.com/'))->withAttribute(
            AuthContext::class,
            new AuthContext(new GenericUser('u-1'), 'session', new Gate()),
        );
        self::assertSame('custom-forbidden', (string) $middleware->process($request, $handler)->getBody());

        $fixed = new RequireAbilityMiddleware('posts.delete', onForbidden: new Response(403, [], 'fixed'));
        self::assertSame('fixed', (string) $fixed->process($request, $handler)->getBody());
    }

    #[Test]
    public function requireRoleHandlesGuestForbiddenAndAllowed(): void
    {
        $middleware = new RequireRoleMiddleware('admin');
        $handler = $this->handler(static fn (): ResponseInterface => new Response(200, [], 'allowed'));

        self::assertSame(401, $middleware->process(new ServerRequest('GET', 'https://example.com/'), $handler)->getStatusCode());

        $userRequest = (new ServerRequest('GET', 'https://example.com/'))->withAttribute(
            AuthContext::class,
            new AuthContext(new GenericUser('u-1', null, ['editor']), 'session', new Gate()),
        );
        $forbiddenResponse = $middleware->process($userRequest, $handler);
        self::assertSame(403, $forbiddenResponse->getStatusCode());
        self::assertSame('Forbidden', (string) $forbiddenResponse->getBody());

        $adminRequest = (new ServerRequest('GET', 'https://example.com/'))->withAttribute(
            AuthContext::class,
            new AuthContext(new GenericUser('u-2', null, ['admin']), 'session', new Gate()),
        );
        $allowedResponse = $middleware->process($adminRequest, $handler);
        self::assertSame(200, $allowedResponse->getStatusCode());
        self::assertSame('allowed', (string) $allowedResponse->getBody());

        $adminUser = new GenericUser('u-3', null, ['admin'], ['posts.read', '*', 'role:editor']);
        $restrictedToken = (new ServerRequest('GET', 'https://example.com/'))->withAttribute(
            AuthContext::class,
            new AuthContext($adminUser, 'custom-api', new Gate(), false, ['posts.read']),
        );
        self::assertSame(403, $middleware->process($restrictedToken, $handler)->getStatusCode());

        $roleScopedToken = (new ServerRequest('GET', 'https://example.com/'))->withAttribute(
            AuthContext::class,
            new AuthContext($adminUser, 'custom-api', new Gate(), false, ['role:admin']),
        );
        self::assertSame(200, $middleware->process($roleScopedToken, $handler)->getStatusCode());

        $wildcardToken = (new ServerRequest('GET', 'https://example.com/'))->withAttribute(
            AuthContext::class,
            new AuthContext($adminUser, 'custom-api', new Gate(), false, ['*']),
        );
        self::assertSame(200, $middleware->process($wildcardToken, $handler)->getStatusCode());

        $emptyToken = (new ServerRequest('GET', 'https://example.com/'))->withAttribute(
            AuthContext::class,
            new AuthContext($adminUser, 'custom-api', new Gate(), false, []),
        );
        self::assertSame(403, $middleware->process($emptyToken, $handler)->getStatusCode());
    }

    #[Test]
    public function requireRoleSupportsCustomCallbacksAndResponse(): void
    {
        $middleware = new RequireRoleMiddleware(
            'admin',
            static fn (): ResponseInterface => new Response(401, [], 'custom-unauth'),
            static fn (): ResponseInterface => new Response(403, [], 'custom-forbidden'),
        );
        $handler = $this->handler(static fn (): ResponseInterface => new Response(200));

        self::assertSame('custom-unauth', (string) $middleware->process(new ServerRequest('GET', 'https://example.com/'), $handler)->getBody());

        $request = (new ServerRequest('GET', 'https://example.com/'))->withAttribute(
            AuthContext::class,
            new AuthContext(new GenericUser('u-1', null, ['editor']), 'session', new Gate()),
        );
        self::assertSame('custom-forbidden', (string) $middleware->process($request, $handler)->getBody());

        $fixed = new RequireRoleMiddleware('admin', onForbidden: new Response(403, [], 'fixed'));
        self::assertSame('fixed', (string) $fixed->process($request, $handler)->getBody());
    }

    #[Test]
    public function middlewaresRejectEmptyConfiguration(): void
    {
        foreach ([
            static fn () => new RequireAbilityMiddleware(''),
            static fn () => new RequireRoleMiddleware(''),
        ] as $case) {
            try {
                $case();
                self::fail('Expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
