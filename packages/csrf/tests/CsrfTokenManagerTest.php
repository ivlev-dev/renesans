<?php

declare(strict_types=1);

namespace Renesans\Csrf\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Csrf\CsrfMiddleware;
use Renesans\Csrf\CsrfToken;
use Renesans\Csrf\CsrfTokenManager;
use Renesans\Csrf\MissingSessionException;
use Renesans\Http\Message\ServerRequest;
use Renesans\Session\Session;

final class CsrfTokenManagerTest extends TestCase
{
    #[Test]
    public function itGeneratesLazyStableAndRegeneratedTokens(): void
    {
        $session = new Session('session-id');
        $request = (new ServerRequest('GET', '/'))->withAttribute(Session::class, $session);
        $manager = new CsrfTokenManager();

        self::assertNull($session->toStorage()['csrfToken']);
        self::assertFalse($manager->verify($request, null));

        $token = $manager->token($request);

        self::assertSame(64, strlen($token));
        self::assertSame($token, $manager->token($request));
        self::assertSame($token, $session->csrfToken());
        self::assertTrue($manager->verify($request, $token));

        $newToken = $manager->regenerate($request);

        self::assertNotSame($token, $newToken);
        self::assertSame($newToken, $session->csrfToken());
        self::assertFalse($manager->verify($request, $token));
        self::assertTrue($manager->verify($request, $newToken));
    }

    #[Test]
    public function itRejectsMissingEmptyAndWrongTokens(): void
    {
        $session = new Session('session-id');
        $request = (new ServerRequest('GET', '/'))->withAttribute(Session::class, $session);
        $manager = new CsrfTokenManager();
        $token = $manager->token($request);

        self::assertFalse($manager->verify($request, null));
        self::assertFalse($manager->verify($request, ''));
        self::assertFalse($manager->verify($request, $token . 'x'));
        self::assertFalse($manager->verify(new ServerRequest('GET', '/'), $token));
    }

    #[Test]
    public function itThrowsWhenSessionIsMissing(): void
    {
        $manager = new CsrfTokenManager();
        $request = new ServerRequest('GET', '/');

        $this->expectException(MissingSessionException::class);
        $manager->token($request);
    }

    #[Test]
    public function itThrowsOnRegenerateWithoutSession(): void
    {
        $manager = new CsrfTokenManager();

        $this->expectException(MissingSessionException::class);
        $manager->regenerate(new ServerRequest('GET', '/'));
    }

    #[Test]
    public function itResolvesTokenFromMiddlewareAttribute(): void
    {
        $session = new Session('session-id');
        $token = $session->csrfToken();
        $request = (new ServerRequest('GET', '/'))
            ->withAttribute(Session::class, $session)
            ->withAttribute(CsrfToken::class, new CsrfToken($token));

        self::assertSame($token, CsrfMiddleware::tokenFromRequest($request));
        self::assertSame($token, CsrfMiddleware::tokenFor($request));
    }
}
