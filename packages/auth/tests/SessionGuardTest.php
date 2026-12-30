<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Auth\AuthenticationException;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\SessionGuard;
use Renesans\Auth\Tests\Support\AuthTestSupport;
use Renesans\Http\Message\ServerRequest;
use Renesans\Session\Session;

final class SessionGuardTest extends TestCase
{
    use AuthTestSupport;

    private function requestWithSession(?Session $session): ServerRequest
    {
        $request = new ServerRequest('GET', 'https://example.com/');

        return $session === null ? $request : $request->withAttribute(Session::class, $session);
    }

    #[Test]
    public function loginStoresIdentifierAndRegeneratesSession(): void
    {
        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('u-1'));
        $guard = new SessionGuard($provider);
        $session = new Session(str_repeat('a', 64));
        $oldId = $session->id();
        $session->set('foo', 'bar');
        $session->flash('status', 'saved');
        $csrf = $session->csrfToken();

        $guard->login($this->requestWithSession($session), new GenericUser('u-1'));

        self::assertNotSame($oldId, $session->id());
        self::assertSame('u-1', $session->get('auth.user_id'));
        self::assertSame('bar', $session->get('foo'));
        self::assertSame('saved', $session->getFlash('status'));
        self::assertNotSame($csrf, $session->csrfToken());
        self::assertTrue($session->isDirty());
        self::assertTrue($session->isRegenerated());
        self::assertSame([$oldId], $session->pendingDestroyIds());
    }

    #[Test]
    public function supportsCustomSessionKey(): void
    {
        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('u-1'));
        $guard = new SessionGuard($provider, 'custom.auth');
        $session = new Session('sess');
        $request = $this->requestWithSession($session);

        $guard->login($request, new GenericUser('u-1'));

        self::assertSame('u-1', $session->get('custom.auth'));
        self::assertSame('u-1', $guard->id($request));
        self::assertNull($session->get('auth.user_id'));
    }

    #[Test]
    public function authenticateReturnsUserFromSession(): void
    {
        $user = new GenericUser('u-1');
        $provider = new InMemoryUserProvider();
        $provider->add($user);
        $guard = new SessionGuard($provider);
        $session = new Session('sess');
        $session->set('auth.user_id', 'u-1');

        self::assertSame($user, $guard->authenticate($this->requestWithSession($session)));
    }

    #[Test]
    public function authenticateReturnsNullWithoutSessionOrIdentifier(): void
    {
        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('u-1'));
        $guard = new SessionGuard($provider);

        self::assertNull($guard->authenticate($this->requestWithSession(null)));
        self::assertNull($guard->id($this->requestWithSession(null)));
        self::assertNull($guard->authenticate($this->requestWithSession(new Session('sess'))));
        self::assertNull($guard->id($this->requestWithSession(new Session('sess'))));
    }

    #[Test]
    public function authenticateRemovesUnknownUserIdentifier(): void
    {
        $provider = new InMemoryUserProvider();
        $guard = new SessionGuard($provider);
        $session = new Session('sess');
        $session->set('auth.user_id', 'ghost');

        self::assertNull($guard->authenticate($this->requestWithSession($session)));
        self::assertFalse($session->has('auth.user_id'));
    }

    #[Test]
    public function loginRequiresSession(): void
    {
        $provider = new InMemoryUserProvider();
        $guard = new SessionGuard($provider);

        $this->expectException(AuthenticationException::class);
        $guard->login($this->requestWithSession(null), new GenericUser('u-1'));
    }

    #[Test]
    public function logoutRemovesIdentifierAndRegeneratesSession(): void
    {
        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('u-1'));
        $guard = new SessionGuard($provider);
        $session = new Session('sess');
        $session->set('auth.user_id', 'u-1');
        $session->set('foo', 'bar');
        $session->flash('status', 'saved');
        $oldId = $session->id();
        $csrf = $session->csrfToken();

        $guard->logout($this->requestWithSession($session));

        self::assertNotSame($oldId, $session->id());
        self::assertNotSame($csrf, $session->csrfToken());
        self::assertFalse($session->has('auth.user_id'));
        self::assertSame('bar', $session->get('foo'));
        self::assertSame('saved', $session->getFlash('status'));
        self::assertTrue($session->isRegenerated());
    }

    #[Test]
    public function logoutWithoutSessionIsNoop(): void
    {
        $guard = new SessionGuard(new InMemoryUserProvider());

        $guard->logout($this->requestWithSession(null));

        self::addToAssertionCount(1);
    }

    #[Test]
    public function rejectsEmptySessionKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SessionGuard(new InMemoryUserProvider(), '');
    }
}
