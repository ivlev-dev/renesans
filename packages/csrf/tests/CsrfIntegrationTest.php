<?php

declare(strict_types=1);

namespace Renesans\Csrf\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Cookie\CookieMiddleware;
use Renesans\Cookie\CookieParser;
use Renesans\Csrf\CsrfMiddleware;
use Renesans\Csrf\Tests\Support\RecordingHandler;
use Renesans\Http\MiddlewareDispatcher;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionMiddleware;
use Renesans\Session\SessionOptions;

final class CsrfIntegrationTest extends TestCase
{
    #[Test]
    public function itProtectsRequestsAcrossSessionCookieRoundTrip(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new InMemorySessionStore($clock);
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $clock);
        $sessionMiddleware = new SessionMiddleware($manager);
        $csrfMiddleware = new CsrfMiddleware();

        $inner = new RecordingHandler(static function (ServerRequestInterface $request): ResponseInterface {
            return new Response(200, [], 'handled');
        });
        $dispatcher = (new MiddlewareDispatcher($inner))->withMiddleware(
            new CookieMiddleware(),
            $sessionMiddleware,
            $csrfMiddleware,
        );

        $getResponse = $dispatcher->handle(new ServerRequest('GET', 'https://example.com/form'));
        $setCookies = $getResponse->getHeader('Set-Cookie');
        self::assertCount(1, $setCookies);

        $cookie = (new CookieParser())->parseSetCookieHeader($setCookies[0]);
        self::assertNotNull($cookie);
        self::assertSame('renesans_session', $cookie->name);

        $token = CsrfMiddleware::tokenFromRequest($inner->request ?? new ServerRequest('GET', '/'));
        self::assertNotNull($token);
        self::assertSame(64, strlen($token));

        $now = 1010;
        $post = (new ServerRequest(
            'POST',
            'https://example.com/form',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['_token' => $token]),
        ))->withCookieParams(['renesans_session' => $cookie->value]);

        $postResponse = $dispatcher->handle($post);
        self::assertSame(200, $postResponse->getStatusCode());
        self::assertSame('handled', (string) $postResponse->getBody());
        self::assertSame($token, CsrfMiddleware::tokenFromRequest($inner->request ?? new ServerRequest('GET', '/')));
        $storedAfterSuccess = $store->read($cookie->value);
        self::assertNotNull($storedAfterSuccess);
        self::assertSame($token, $storedAfterSuccess['csrfToken']);

        $now = 1020;
        $badPost = (new ServerRequest(
            'POST',
            'https://example.com/form',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            '_token=invalid',
        ))->withCookieParams(['renesans_session' => $cookie->value]);

        $badResponse = $dispatcher->handle($badPost);
        self::assertSame(403, $badResponse->getStatusCode());
        self::assertSame('Invalid CSRF token', (string) $badResponse->getBody());
        self::assertSame([], $badResponse->getHeader('Set-Cookie'));

        $sessionData = $store->read($cookie->value);
        self::assertNotNull($sessionData);
        self::assertSame($token, $sessionData['csrfToken']);
    }

    #[Test]
    public function itAllowsCreatingSessionOnProtectedRequestWithValidTokenFromExistingSession(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new InMemorySessionStore($clock);
        $manager = new SessionManager($store, new SessionOptions(gcProbability: 0), $clock);
        $session = $manager->start(new ServerRequest('GET', 'https://example.com/'));
        $token = $session->csrfToken();
        $cookie = $manager->save($session);
        self::assertNotNull($cookie);

        $inner = new RecordingHandler();
        $dispatcher = (new MiddlewareDispatcher($inner))->withMiddleware(
            new CookieMiddleware(),
            new SessionMiddleware($manager),
            new CsrfMiddleware(),
        );

        $now = 1005;
        $post = (new ServerRequest(
            'POST',
            'https://example.com/action',
            ['X-CSRF-Token' => $token],
        ))->withCookieParams(['renesans_session' => $session->id()]);

        self::assertSame(200, $dispatcher->handle($post)->getStatusCode());
        self::assertSame($token, CsrfMiddleware::tokenFromRequest($inner->request ?? new ServerRequest('GET', '/')));
    }
}
