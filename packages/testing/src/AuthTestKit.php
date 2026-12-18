<?php

declare(strict_types=1);

namespace Renesans\Testing;

use Renesans\Auth\AuthManager;
use Renesans\Auth\GenericUser;
use Renesans\Auth\Gate;
use Renesans\Auth\InMemoryRememberTokenStore;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\RememberMeManager;
use Renesans\Auth\RememberMeOptions;
use Renesans\Auth\SessionGuard;
use Renesans\Auth\UserInterface;
use Renesans\Session\Session;

final class AuthTestKit
{
    private readonly TestClock $clock;

    private readonly SessionTestHelper $sessions;

    private readonly UserFactory $users;

    private readonly InMemoryUserProvider $provider;

    private readonly Gate $gate;

    private readonly SessionGuard $sessionGuard;

    private readonly PasswordAuthenticator $authenticator;

    private readonly InMemoryRememberTokenStore $rememberStore;

    private readonly RememberMeManager $rememberMe;

    private readonly AuthManager $manager;

    public function __construct(
        ?TestClock $clock = null,
        ?SessionTestHelper $sessions = null,
        ?UserFactory $users = null,
        ?Gate $gate = null,
        ?InMemoryUserProvider $provider = null,
        ?InMemoryRememberTokenStore $rememberStore = null,
        ?RememberMeOptions $rememberOptions = null,
    ) {
        if ($clock !== null) {
            $resolvedClock = $clock;
        } elseif ($sessions !== null) {
            $resolvedClock = $sessions->clock();
        } else {
            $resolvedClock = new TestClock();
        }

        $this->clock = $resolvedClock;
        $this->sessions = $sessions ?? new SessionTestHelper($resolvedClock);
        $this->users = $users ?? new UserFactory();
        $this->provider = $provider ?? new InMemoryUserProvider();
        $this->gate = $gate ?? new Gate();
        $this->sessionGuard = new SessionGuard($this->provider);
        $this->authenticator = new PasswordAuthenticator($this->provider, $this->users->hasher());
        $this->rememberStore = $rememberStore ?? new InMemoryRememberTokenStore();
        $this->rememberMe = new RememberMeManager(
            $this->rememberStore,
            $this->provider,
            $rememberOptions ?? new RememberMeOptions(secure: $this->sessions->options()->secure),
            $resolvedClock->toClosure(),
        );
        $this->manager = new AuthManager(
            $this->sessionGuard,
            $this->authenticator,
            null,
            $this->rememberMe,
            $this->gate,
        );
    }

    public function clock(): TestClock
    {
        return $this->clock;
    }

    public function sessions(): SessionTestHelper
    {
        return $this->sessions;
    }

    public function users(): UserFactory
    {
        return $this->users;
    }

    public function provider(): InMemoryUserProvider
    {
        return $this->provider;
    }

    public function gate(): Gate
    {
        return $this->gate;
    }

    public function sessionGuard(): SessionGuard
    {
        return $this->sessionGuard;
    }

    public function authenticator(): PasswordAuthenticator
    {
        return $this->authenticator;
    }

    public function rememberStore(): InMemoryRememberTokenStore
    {
        return $this->rememberStore;
    }

    public function rememberMe(): RememberMeManager
    {
        return $this->rememberMe;
    }

    public function manager(): AuthManager
    {
        return $this->manager;
    }

    /**
     * @param array<string, string> $credentials
     */
    public function addUser(GenericUser $user, array $credentials = []): GenericUser
    {
        return $this->users->register($this->provider, $user, $credentials);
    }

    /**
     * @param list<string> $roles
     * @param list<string> $permissions
     * @param array<string, mixed> $attributes
     */
    public function createUser(
        string $id = 'user-1',
        ?string $password = 'password',
        array $roles = ['user'],
        array $permissions = [],
        array $attributes = [],
    ): GenericUser {
        return $this->addUser($this->users->create($id, $password, $roles, $permissions, $attributes));
    }

    /**
     * @param list<string> $roles
     * @param list<string> $permissions
     * @param array<string, mixed> $attributes
     */
    public function createUserForEmail(
        string $email,
        ?string $id = null,
        ?string $password = 'password',
        array $roles = ['user'],
        array $permissions = [],
        array $attributes = [],
    ): GenericUser {
        return $this->addUser($this->users->createForEmail($email, $id, $password, $roles, $permissions, $attributes));
    }

    public function loginSession(Session $session, UserInterface $user): Session
    {
        $session->set($this->sessionGuard->sessionKey(), $user->getAuthIdentifier());
        $this->sessions->manager()->save($session);

        return $session;
    }

    public function login(TestClient $client, UserInterface $user, bool $remember = false): TestClient
    {
        [, $cookie] = $this->sessions->createSessionWithCookie([
            $this->sessionGuard->sessionKey() => $user->getAuthIdentifier(),
        ]);
        $client->withCookie($cookie);

        if ($remember) {
            $this->remember($client, $user);
        }

        return $client;
    }

    public function remember(TestClient $client, UserInterface $user): TestClient
    {
        $client->withCookie($this->rememberMe->issueCookie($user));

        return $client;
    }
}
