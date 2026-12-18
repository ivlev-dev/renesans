<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\AuthenticationException;
use Renesans\Auth\AuthContext;
use Renesans\Auth\AuthManager;
use Renesans\Auth\AuthorizationException;
use Renesans\Auth\Gate;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryRememberTokenStore;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\JwtGuard;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\RememberMeManager;
use Renesans\Auth\RememberMeOptions;
use Renesans\Auth\SessionGuard;
use Renesans\Auth\Tests\Support\AuthTestSupport;
use Renesans\Cookie\CookieJar;
use Renesans\Http\Message\ServerRequest;
use Renesans\Session\Session;

final class AuthManagerTest extends TestCase
{
    use AuthTestSupport;

    private int $now = 1000;

    private InMemoryUserProvider $provider;

    private SessionGuard $sessionGuard;

    private InMemoryRememberTokenStore $rememberStore;

    private RememberMeManager $rememberMe;

    private JwtGuard $jwtGuard;

    private Gate $gate;

    private AuthManager $manager;

    protected function setUp(): void
    {
        $hasher = $this->fastHasher();
        $this->provider = new InMemoryUserProvider();
        $this->provider->add(
            new GenericUser('u-1', $hasher->hash('Secret123'), ['editor'], ['posts.update'], ['name' => 'Alice']),
            ['email' => 'alice@example.com'],
        );
        $this->provider->add(new GenericUser('u-2', $hasher->hash('Other123'), ['user'], []), ['email' => 'bob@example.com']);
        $now = 1000;
        $clock = $this->clock($now);
        $this->sessionGuard = new SessionGuard($this->provider);
        $authenticator = new PasswordAuthenticator($this->provider, $hasher);
        $this->rememberStore = new InMemoryRememberTokenStore();
        $this->rememberMe = new RememberMeManager(
            $this->rememberStore,
            $this->provider,
            new RememberMeOptions(lifetime: 3600),
            $clock,
        );
        $this->jwtGuard = new JwtGuard($this->provider, $this->jwtManager($clock), clock: $clock);
        $this->gate = new Gate();
        $this->gate->define('posts.delete', static fn ($user, string $id = ''): bool => $user->getAuthIdentifier() === 'u-1' && $id === 'post-1');
        $this->manager = new AuthManager(
            $this->sessionGuard,
            $authenticator,
            $this->jwtGuard,
            $this->rememberMe,
            $this->gate,
        );
    }

    private function request(?Session $session = null, ?CookieJar $jar = null): ServerRequest
    {
        $request = new ServerRequest('GET', 'https://example.com/');

        if ($session !== null) {
            $request = $request->withAttribute(Session::class, $session);
        }

        if ($jar !== null) {
            $request = $request->withAttribute(CookieJar::class, $jar);
        }

        return $request;
    }

    #[Test]
    public function guestRequestHasEmptyContext(): void
    {
        $session = new Session('sess');
        $context = $this->manager->authenticate($this->request($session));

        self::assertFalse($context->isAuthenticated());
        self::assertNull($context->user);
        self::assertSame('session', $context->guard());
        self::assertFalse($context->viaRemember());
        self::assertNull($this->manager->user($this->request($session)));
        self::assertFalse($this->manager->check($this->request($session)));
        self::assertTrue($this->manager->guest($this->request($session)));
        self::assertNull($this->manager->id($this->request($session)));
    }

    #[Test]
    public function attemptLogsInUserAndStoresSession(): void
    {
        $session = new Session('sess');
        $request = $this->request($session);

        $user = $this->manager->attempt($request, [
            'email' => 'alice@example.com',
            'password' => 'Secret123',
        ]);

        self::assertNotNull($user);
        self::assertSame('u-1', $user->getAuthIdentifier());
        self::assertSame('u-1', $session->get('auth.user_id'));
        self::assertTrue($session->isRegenerated());
        self::assertSame($user, $this->manager->user($request));
        self::assertTrue($this->manager->check($request));
        self::assertFalse($this->manager->guest($request));
        self::assertSame('u-1', $this->manager->id($request));
    }

    #[Test]
    public function attemptRehashUpdatesProviderAndReturnsUpdatedUser(): void
    {
        $oldHasher = new \Renesans\Password\PasswordHasher(new \Renesans\Password\PasswordHasherOptions(
            algorithm: \Renesans\Password\PasswordAlgorithm::Bcrypt,
            bcryptCost: 4,
        ));
        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('u-1', $oldHasher->hash('Secret123')), ['email' => 'alice@example.com']);
        $manager = new AuthManager(
            new SessionGuard($provider),
            new PasswordAuthenticator($provider, $this->fastHasher()),
        );
        $session = new Session('sess');
        $request = $this->request($session);

        $user = $manager->attempt($request, ['email' => 'alice@example.com', 'password' => 'Secret123']);

        self::assertNotNull($user);
        $hash = $user->getAuthPassword();
        self::assertNotNull($hash);
        self::assertStringStartsWith('$argon2id$', $hash);
        self::assertSame($hash, $provider->retrieveById('u-1')?->getAuthPassword());
    }

    #[Test]
    public function attemptWithWrongCredentialsDoesNotAuthenticateOrSetRememberCookie(): void
    {
        $session = new Session('sess');
        $jar = new CookieJar();
        $request = $this->request($session, $jar);

        $result = $this->manager->attempt($request, [
            'email' => 'alice@example.com',
            'password' => 'Wrong123',
        ], true);

        self::assertNull($result);
        self::assertFalse($session->has('auth.user_id'));
        self::assertFalse($session->isRegenerated());
        self::assertSame(0, $jar->count());
        self::assertSame(0, $this->rememberStore->count());
    }

    #[Test]
    public function attemptWithRememberQueuesRememberCookie(): void
    {
        $session = new Session('sess');
        $jar = new CookieJar();
        $request = $this->request($session, $jar);

        $user = $this->manager->attempt($request, [
            'email' => 'alice@example.com',
            'password' => 'Secret123',
        ], true);

        self::assertNotNull($user);
        self::assertSame(1, $jar->count());
        $cookie = $jar->get('renesans_remember');
        self::assertNotNull($cookie);
        self::assertNotSame('', $cookie->value);
        self::assertSame(1, $this->rememberStore->count());
    }

    #[Test]
    public function loginWithRememberQueuesRememberCookie(): void
    {
        $session = new Session('sess');
        $jar = new CookieJar();
        $request = $this->request($session, $jar);
        $user = $this->provider->retrieveById('u-1');
        self::assertNotNull($user);

        $this->manager->login($request, $user, true);

        self::assertSame('u-1', $session->get('auth.user_id'));
        self::assertTrue($jar->has('renesans_remember'));
        self::assertSame(1, $this->rememberStore->count());
    }

    #[Test]
    public function loginWithoutSessionThrows(): void
    {
        $user = $this->provider->retrieveById('u-1');
        self::assertNotNull($user);

        $this->expectException(AuthenticationException::class);
        $this->manager->login($this->request(), $user);
    }

    #[Test]
    public function logoutClearsSessionAndRememberToken(): void
    {
        $session = new Session('sess');
        $jar = new CookieJar();
        $request = $this->request($session, $jar);
        $user = $this->provider->retrieveById('u-1');
        self::assertNotNull($user);
        $this->manager->login($request, $user, true);
        $rememberCookie = $jar->get('renesans_remember');
        self::assertNotNull($rememberCookie);
        $oldId = $session->id();
        $logoutRequest = $this->request($session, new CookieJar())
            ->withCookieParams(['renesans_remember' => $rememberCookie->value]);
        $logoutJar = CookieJar::class;
        $logoutRequest = $logoutRequest->withAttribute(CookieJar::class, new CookieJar());

        $this->manager->logout($logoutRequest);

        self::assertNotSame($oldId, $session->id());
        self::assertFalse($session->has('auth.user_id'));
        self::assertSame(0, $this->rememberStore->count());
        $logoutRequestJar = $logoutRequest->getAttribute($logoutJar);
        self::assertInstanceOf(CookieJar::class, $logoutRequestJar);
        $forget = $logoutRequestJar->get('renesans_remember');
        self::assertNotNull($forget);
        self::assertTrue($forget->isDeleted());
    }

    #[Test]
    public function rememberCookieAuthenticatesAndRotates(): void
    {
        $user = $this->provider->retrieveById('u-1');
        self::assertNotNull($user);
        $cookie = $this->rememberMe->login(new ServerRequest('GET', 'https://example.com/'), $user);
        $session = new Session('sess');
        $jar = new CookieJar();
        $request = $this->request($session, $jar)->withCookieParams(['renesans_remember' => $cookie->value]);

        $context = $this->manager->authenticate($request);

        self::assertTrue($context->isAuthenticated());
        self::assertSame($user, $context->user());
        self::assertSame('session', $context->guard());
        self::assertTrue($context->viaRemember());
        self::assertSame('u-1', $session->get('auth.user_id'));
        self::assertTrue($session->isRegenerated());
        $newCookie = $jar->get('renesans_remember');
        self::assertNotNull($newCookie);
        self::assertNotSame($cookie->value, $newCookie->value);
        self::assertSame(1, $this->rememberStore->count());
    }

    #[Test]
    public function rememberCookieWorksWithoutSessionAttribute(): void
    {
        $user = $this->provider->retrieveById('u-1');
        self::assertNotNull($user);
        $cookie = $this->rememberMe->login(new ServerRequest('GET', 'https://example.com/'), $user);
        $request = $this->request()->withCookieParams(['renesans_remember' => $cookie->value]);

        $context = $this->manager->authenticate($request);

        self::assertSame($user, $context->user());
        self::assertTrue($context->viaRemember());
    }

    #[Test]
    public function invalidRememberCookieQueuesForgetCookie(): void
    {
        $session = new Session('sess');
        $jar = new CookieJar();
        $request = $this->request($session, $jar)->withCookieParams(['renesans_remember' => 'invalid']);

        $context = $this->manager->authenticate($request);

        self::assertFalse($context->isAuthenticated());
        $forget = $jar->get('renesans_remember');
        self::assertNotNull($forget);
        self::assertTrue($forget->isDeleted());
    }

    #[Test]
    public function sessionAuthenticationReturnsSessionGuardContext(): void
    {
        $session = new Session('sess');
        $session->set('auth.user_id', 'u-1');
        $context = $this->manager->authenticate($this->request($session));

        self::assertSame('u-1', $context->id());
        self::assertSame('session', $context->guard());
        self::assertFalse($context->viaRemember());
    }

    #[Test]
    public function validBearerTakesPrecedenceOverSession(): void
    {
        $session = new Session('sess');
        $session->set('auth.user_id', 'u-1');
        $user = $this->provider->retrieveById('u-2');
        self::assertNotNull($user);
        $token = $this->jwtGuard->issueToken($user);
        $request = $this->request($session)
            ->withHeader('Authorization', 'Bearer ' . $token);

        $context = $this->manager->authenticate($request);

        self::assertSame('u-2', $context->id());
        self::assertSame('jwt', $context->guard());
        self::assertFalse($context->viaRemember());
    }

    #[Test]
    public function invalidBearerReturnsGuestEvenWithValidSession(): void
    {
        $session = new Session('sess');
        $session->set('auth.user_id', 'u-1');
        $jar = new CookieJar();
        $request = $this->request($session, $jar)
            ->withHeader('Authorization', 'Bearer invalid-token');

        $context = $this->manager->authenticate($request);

        self::assertFalse($context->isAuthenticated());
        self::assertSame('jwt', $context->guard());
        self::assertSame('u-1', $session->get('auth.user_id'));
    }

    #[Test]
    public function nonBearerAuthorizationFallsBackToSession(): void
    {
        $session = new Session('sess');
        $session->set('auth.user_id', 'u-1');
        $request = $this->request($session)
            ->withHeader('Authorization', 'Basic dXNlcjpwYXNz');

        $context = $this->manager->authenticate($request);

        self::assertSame('u-1', $context->id());
        self::assertSame('session', $context->guard());
    }

    #[Test]
    public function sessionGuardIsUsedWhenJwtGuardIsAbsent(): void
    {
        $manager = new AuthManager(
            $this->sessionGuard,
            new PasswordAuthenticator($this->provider, $this->fastHasher()),
        );
        $session = new Session('sess');
        $session->set('auth.user_id', 'u-1');
        $request = $this->request($session)->withHeader('Authorization', 'Bearer invalid');

        $context = $manager->authenticate($request);

        self::assertSame('u-1', $context->id());
        self::assertSame('session', $context->guard());
    }

    #[Test]
    public function contextUsesCachedAuthContextAttribute(): void
    {
        $gate = new Gate();
        $cached = new AuthContext(new GenericUser('cached'), 'jwt', $gate, true);
        $request = $this->request()->withAttribute(AuthContext::class, $cached);

        self::assertSame($cached, $this->manager->context($request));
        self::assertSame('cached', $this->manager->user($request)?->getAuthIdentifier());
        self::assertSame('cached', $this->manager->id($request));
        self::assertTrue($this->manager->check($request));
    }

    #[Test]
    public function canAndAuthorizeUseGateAndContext(): void
    {
        $session = new Session('sess');
        $session->set('auth.user_id', 'u-1');
        $request = $this->request($session);

        self::assertTrue($this->manager->can($request, 'posts.delete', 'post-1'));
        self::assertFalse($this->manager->can($request, 'posts.delete', 'post-2'));
        self::assertTrue($this->manager->can($request, 'posts.update'));
        $this->manager->authorize($request, 'posts.delete', 'post-1');

        try {
            $this->manager->authorize($request, 'posts.delete', 'post-2');
            self::fail('Expected AuthorizationException');
        } catch (AuthorizationException $exception) {
            self::assertSame('posts.delete', $exception->getAbility());
            self::assertSame('u-1', $exception->getUser()?->getAuthIdentifier());
        }

        $guestRequest = $this->request(new Session('guest'));
        self::assertFalse($this->manager->can($guestRequest, 'posts.delete', 'post-1'));

        try {
            $this->manager->authorize($guestRequest, 'posts.delete', 'post-1');
            self::fail('Expected AuthorizationException');
        } catch (AuthorizationException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function gateReturnsConfiguredOrLazyInstance(): void
    {
        self::assertSame($this->gate, $this->manager->gate());
        $manager = new AuthManager(
            $this->sessionGuard,
            new PasswordAuthenticator($this->provider, $this->fastHasher()),
        );
        $gate = $manager->gate();
        self::assertSame($gate, $manager->gate());
        self::assertInstanceOf(Gate::class, $gate);
    }

    #[Test]
    public function queueCookieIgnoresMissingJar(): void
    {
        $cookie = new \Renesans\Cookie\Cookie('test', 'value');
        $request = $this->request();

        $this->manager->queueCookie($request, $cookie);

        $this->addToAssertionCount(1);
    }
}
