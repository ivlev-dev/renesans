<?php

declare(strict_types=1);

namespace Renesans\Testing\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\AuthMiddleware;
use Renesans\Cookie\CookieMiddleware;
use Renesans\Csrf\CsrfMiddleware;
use Renesans\Http\Message\Response;
use Renesans\Http\Router;
use Renesans\Session\SessionMiddleware;
use Renesans\Testing\AuthTestKit;
use Renesans\Testing\TestClient;

final class IntegrationTest extends TestCase
{
    private function router(AuthTestKit $kit): Router
    {
        $router = new Router();

        $router->get('/auth/csrf', static function (ServerRequestInterface $request): ResponseInterface {
            $session = SessionMiddleware::sessionFromRequest($request);

            if ($session === null) {
                return new Response(500, ['Content-Type' => 'application/json'], '{"error":"no session"}');
            }

            return new Response(
                200,
                ['Content-Type' => 'application/json'],
                json_encode(['token' => $session->csrfToken()]) ?: '{}',
            );
        });

        $router->post('/login', static function (ServerRequestInterface $request) use ($kit): ResponseInterface {
            $user = $kit->manager()->attempt($request, [
                'email' => 'alice@example.com',
                'password' => 'secret',
            ], true);

            if ($user === null) {
                return new Response(422, ['Content-Type' => 'application/json'], '{"error":"invalid"}');
            }

            return new Response(
                200,
                ['Content-Type' => 'application/json'],
                json_encode(['id' => $user->getAuthIdentifier()]) ?: '{}',
            );
        });

        $router->get('/me', static function (ServerRequestInterface $request): ResponseInterface {
            $context = AuthMiddleware::contextFromRequest($request);

            if ($context === null || !$context->isAuthenticated()) {
                return new Response(401, ['Content-Type' => 'application/json'], '{"error":"unauthenticated"}');
            }

            return new Response(
                200,
                ['Content-Type' => 'application/json'],
                json_encode([
                    'id' => $context->id(),
                    'roles' => $context->user()?->getRoles(),
                    'via_remember' => $context->viaRemember(),
                    'session_id' => SessionMiddleware::sessionFromRequest($request)?->id(),
                ]) ?: '{}',
            );
        });

        $router->post('/logout', static function (ServerRequestInterface $request) use ($kit): ResponseInterface {
            $kit->manager()->logout($request);

            return new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}');
        });

        $router->post('/submit', static function (ServerRequestInterface $request): ResponseInterface {
            $parsed = $request->getParsedBody();

            return new Response(
                200,
                ['Content-Type' => 'application/json'],
                json_encode(['received' => is_array($parsed) ? $parsed : []]) ?: '{}',
            );
        });

        return $router;
    }

    /**
     * @return list<object>
     */
    private function middleware(AuthTestKit $kit): array
    {
        return [
            new CookieMiddleware(),
            $kit->sessions()->middleware(),
            new AuthMiddleware($kit->manager()),
            new CsrfMiddleware(),
        ];
    }

    #[Test]
    public function realMiddlewareStackSupportsCsrfLoginRememberMeLogoutAndLoginAs(): void
    {
        $kit = new AuthTestKit();
        $user = $kit->createUser(
            'u-1',
            'secret',
            ['admin'],
            ['posts.update'],
            ['email' => 'alice@example.com', 'name' => 'Alice'],
        );
        $router = $this->router($kit);
        $middleware = $this->middleware($kit);

        $client = TestClient::fromRouter($router, $middleware, clock: $kit->clock())
            ->withCsrf('/auth/csrf', 'X-CSRF-Token', true);

        $guest = $client->get('/me');
        self::assertSame(401, $guest->status());
        self::assertSame('unauthenticated', $guest->json('error'));

        $submit = $client->post('/submit', ['field' => 'value']);
        self::assertSame(200, $submit->status());
        self::assertSame(['field' => 'value'], $submit->json('received'));
        self::assertNotNull($client->csrfToken());
        self::assertSame(64, strlen((string) $client->csrfToken()));
        self::assertNotNull($client->cookie('renesans_session'));
        self::assertSame($client->csrfToken(), $client->lastRequest()?->getHeaderLine('X-CSRF-Token'));

        $sessionCookie = $client->cookie('renesans_session');
        self::assertNotNull($sessionCookie);
        $badClient = TestClient::fromRouter($router, $middleware, clock: $kit->clock())
            ->withCsrf('/auth/csrf')
            ->withCsrfToken('invalid-token')
            ->withCookie($sessionCookie);
        $forbidden = $badClient->post('/submit', ['field' => 'value']);
        self::assertSame(403, $forbidden->status());
        self::assertSame('Invalid CSRF token', $forbidden->body());

        $login = $client->post('/login', [
            'email' => 'alice@example.com',
            'password' => 'secret',
        ]);
        self::assertSame(200, $login->status());
        self::assertSame('u-1', $login->json('id'));
        $rememberCookie = $client->cookie('renesans_remember');
        self::assertNotNull($rememberCookie);
        self::assertNotNull($client->cookie('renesans_session'));

        $me = $client->get('/me');
        self::assertSame(200, $me->status());
        self::assertSame('u-1', $me->json('id'));
        self::assertSame(['admin'], $me->json('roles'));
        self::assertFalse($me->json('via_remember'));

        $acting = TestClient::fromRouter($router, $middleware, clock: $kit->clock())->withAuth($kit);
        $acting->asUser($user);
        $actingResponse = $acting->get('/me');
        self::assertSame(200, $actingResponse->status());
        self::assertSame('u-1', $actingResponse->json('id'));
        self::assertSame(['admin'], $actingResponse->json('roles'));

        $rememberClient = TestClient::fromRouter($router, $middleware, clock: $kit->clock())
            ->withCookie($rememberCookie);
        $rememberResponse = $rememberClient->get('/me');
        self::assertSame(200, $rememberResponse->status());
        self::assertSame('u-1', $rememberResponse->json('id'));
        self::assertTrue($rememberResponse->json('via_remember'));
        $rotated = $rememberClient->cookie('renesans_remember');
        self::assertNotNull($rotated);
        self::assertNotSame($rememberCookie->value, $rotated->value);
        self::assertNotNull($rememberClient->cookie('renesans_session'));

        $logout = $client->post('/logout');
        self::assertSame(200, $logout->status());
        self::assertTrue($logout->json('ok'));
        self::assertNull($client->cookie('renesans_remember'));
        self::assertSame(401, $client->get('/me')->status());
    }

    #[Test]
    public function loginAsWithoutAuthKitUsesSessionAttribute(): void
    {
        $kit = new AuthTestKit();
        $user = $kit->createUser('u-7', 'password', ['user']);
        $session = $kit->sessions()->createSession(['existing' => 'data']);

        $client = TestClient::fromHandler(
            static function (ServerRequestInterface $request): ResponseInterface {
                $session = SessionMiddleware::sessionFromRequest($request);
                $context = AuthMiddleware::contextFromRequest($request);

                return new Response(
                    200,
                    ['Content-Type' => 'application/json'],
                    json_encode([
                        'user_id' => $context?->id(),
                        'existing' => $session?->get('existing'),
                    ]) ?: '{}',
                );
            },
            [new AuthMiddleware($kit->manager())],
            baseUri: 'http://localhost',
        );
        $client->withSession($session)->loginAs($user);
        $response = $client->get('/me');

        self::assertSame(200, $response->status());
        self::assertSame('u-7', $response->json('user_id'));
        self::assertSame('data', $response->json('existing'));
    }
}
