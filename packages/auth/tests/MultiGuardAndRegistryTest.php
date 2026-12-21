<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\AuthException;
use Renesans\Auth\AuthManager;
use Renesans\Auth\GuardInterface;
use Renesans\Auth\GuardRegistry;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\RememberMeGuard;
use Renesans\Auth\RememberMeManager;
use Renesans\Auth\RememberMeOptions;
use Renesans\Auth\InMemoryRememberTokenStore;
use Renesans\Auth\SessionGuard;
use Renesans\Auth\Tests\Support\AuthTestSupport;
use Renesans\Auth\UserInterface;
use Renesans\Http\Message\ServerRequest;
use Renesans\Session\Session;

final class MultiGuardAndRegistryTest extends TestCase
{
    use AuthTestSupport;

    #[Test]
    public function guardRegistryStoresOrderedNamedGuards(): void
    {
        $provider = new InMemoryUserProvider();
        $provider->add($this->user('u-1'));
        $session = new SessionGuard($provider);
        $first = new HeaderGuard('X-Auth', 'one', $this->user('u-1'));
        $second = new HeaderGuard('X-Auth', 'two', $this->user('u-2'));

        $registry = new GuardRegistry(['first' => $first]);
        $registry->register('second', $second)->register('session', $session);

        self::assertSame(['first', 'second', 'session'], $registry->names());
        self::assertTrue($registry->has('first'));
        self::assertFalse($registry->has('missing'));
        self::assertSame($first, $registry->get('first'));
        self::assertNull($registry->get('missing'));
        self::assertSame($second, $registry->getOrFail('second'));
        self::assertCount(3, $registry->all());

        $registry->remove('first');
        self::assertSame(['second', 'session'], $registry->names());

        try {
            $registry->getOrFail('first');
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        foreach (['' => $first, 'bad name' => $first, 'bad/name' => $first, "\0" => $first] as $name => $guard) {
            try {
                $registry->register($name, $guard);
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function customGuardAuthenticatesWithRegistryName(): void
    {
        $provider = new InMemoryUserProvider();
        $user = $this->user('u-1');
        $provider->add($user);
        $session = new SessionGuard($provider);
        $missing = new HeaderGuard('X-Auth', 'never', $user);
        $custom = new HeaderGuard('X-Auth', 'secret-header', $user);
        $registry = new GuardRegistry([
            'missing' => $missing,
            'custom' => $custom,
            'session' => $session,
        ]);
        $manager = new AuthManager(
            $session,
            new PasswordAuthenticator($provider, $this->fastHasher()),
            guards: $registry,
        );

        $request = (new ServerRequest('GET', 'https://example.com/'))->withHeader('X-Auth', 'secret-header');
        $context = $manager->authenticate($request);

        self::assertTrue($context->isAuthenticated());
        self::assertSame($user, $context->user());
        self::assertSame('custom', $context->guard());
        self::assertSame('u-1', $manager->id($request));
        self::assertSame(['missing', 'custom', 'session'], $manager->guards()->names());
        self::assertSame($custom, $manager->guard('custom'));
    }

    #[Test]
    public function guardOrderIsConfigurable(): void
    {
        $provider = new InMemoryUserProvider();
        $firstUser = $this->user('u-1');
        $secondUser = $this->user('u-2');
        $provider->add($firstUser);
        $provider->add($secondUser);
        $session = new SessionGuard($provider);
        $authenticator = new PasswordAuthenticator($provider, $this->fastHasher());
        $request = (new ServerRequest('GET', 'https://example.com/'))->withHeader('X-Auth', 'both');

        $first = new HeaderGuard('X-Auth', 'both', $firstUser);
        $second = new HeaderGuard('X-Auth', 'both', $secondUser);

        $firstWins = new AuthManager(
            $session,
            $authenticator,
            guards: new GuardRegistry(['first' => $first, 'second' => $second, 'session' => $session]),
        );
        $secondWins = new AuthManager(
            $session,
            $authenticator,
            guards: new GuardRegistry(['second' => $second, 'first' => $first, 'session' => $session]),
        );

        $firstContext = $firstWins->authenticate($request);
        $secondContext = $secondWins->authenticate($request);

        self::assertSame('first', $firstContext->guard());
        self::assertSame('u-1', $firstContext->id());
        self::assertSame('second', $secondContext->guard());
        self::assertSame('u-2', $secondContext->id());
    }

    #[Test]
    public function namedGuardSelectionAndExplicitChainWork(): void
    {
        $provider = new InMemoryUserProvider();
        $user = $this->user('u-1');
        $other = $this->user('u-2');
        $provider->add($user);
        $provider->add($other);
        $session = new SessionGuard($provider);
        $custom = new HeaderGuard('X-Auth', 'custom', $user);
        $manager = new AuthManager(
            $session,
            new PasswordAuthenticator($provider, $this->fastHasher()),
            guards: new GuardRegistry([
                'custom' => $custom,
                'session' => $session,
            ]),
        );

        $sessionState = new Session('sess');
        $sessionState->set('auth.user_id', 'u-2');
        $request = (new ServerRequest('GET', 'https://example.com/'))
            ->withAttribute(Session::class, $sessionState)
            ->withHeader('X-Auth', 'custom');

        $default = $manager->authenticate($request);
        self::assertSame('custom', $default->guard());
        self::assertSame('u-1', $default->id());

        $viaCustom = $manager->authenticateUsing($request, 'custom');
        self::assertSame('custom', $viaCustom->guard());
        self::assertSame('u-1', $viaCustom->id());

        $viaSession = $manager->authenticate($request, 'session');
        self::assertSame('session', $viaSession->guard());
        self::assertSame('u-2', $viaSession->id());

        $chain = $manager->authenticateChain($request, ['session', 'custom']);
        self::assertSame('session', $chain->guard());
        self::assertSame('u-2', $chain->id());

        $guestChain = $manager->authenticateChain(new ServerRequest('GET', 'https://example.com/'), ['custom', 'session']);
        self::assertFalse($guestChain->isAuthenticated());
        self::assertSame('session', $guestChain->guard());

        foreach ([
            fn () => $manager->authenticateUsing($request, 'missing'),
            fn () => $manager->authenticateChain($request, []),
            fn () => $manager->authenticateChain($request, ['missing']),
        ] as $call) {
            try {
                $call();
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function defaultRegistryKeepsLegacyJwtSessionApiRememberOrder(): void
    {
        $provider = new InMemoryUserProvider();
        $provider->add($this->user('u-1'));
        $session = new SessionGuard($provider);
        $rememberMe = new RememberMeManager(new InMemoryRememberTokenStore(), $provider, new RememberMeOptions(secure: false));
        $manager = new AuthManager(
            $session,
            new PasswordAuthenticator($provider, $this->fastHasher()),
            null,
            $rememberMe,
        );

        self::assertSame(['session', 'remember'], $manager->guards()->names());
        $remember = $manager->guard('remember');
        self::assertInstanceOf(RememberMeGuard::class, $remember);
        self::assertSame('session', $remember->contextGuard());
        self::assertSame($rememberMe, $remember->rememberMe());
        self::assertSame($session, $remember->sessionGuard());
    }
}

final class HeaderGuard implements GuardInterface
{
    public function __construct(
        private readonly string $header,
        private readonly string $value,
        private readonly UserInterface $user,
    ) {
    }

    public function authenticate(ServerRequestInterface $request): ?UserInterface
    {
        return $request->getHeaderLine($this->header) === $this->value ? $this->user : null;
    }

    public function login(ServerRequestInterface $request, UserInterface $user): void
    {
        throw new AuthException('Stateless test guard.');
    }

    public function logout(ServerRequestInterface $request): void
    {
        throw new AuthException('Stateless test guard.');
    }
}
