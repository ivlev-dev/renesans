<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Auth\AuthManager;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryRememberTokenStore;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\RememberMeManager;
use Renesans\Auth\RememberMeOptions;
use Renesans\Auth\SessionGuard;
use Renesans\Cookie\CookieJar;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Password\PasswordHasher;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\Session;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionMiddleware;
use Renesans\Session\SessionOptions;
use Renesans\TwoFactor\ChallengeExpiredException;
use Renesans\TwoFactor\EnrollmentResult;
use Renesans\TwoFactor\InMemoryRecoveryCodeStore;
use Renesans\TwoFactor\InMemoryTimeStepStore;
use Renesans\TwoFactor\InMemoryTwoFactorStore;
use Renesans\TwoFactor\RecoveryCodeManager;
use Renesans\TwoFactor\RequireTwoFactorChallengeMiddleware;
use Renesans\TwoFactor\SessionTwoFactorChallengeStore;
use Renesans\TwoFactor\Tests\Support\TwoFactorTestSupport;
use Renesans\TwoFactor\TooManyAttemptsException;
use Renesans\TwoFactor\Totp;
use Renesans\TwoFactor\TotpManager;
use Renesans\TwoFactor\TwoFactorChallenge;
use Renesans\TwoFactor\TwoFactorChallengeManager;
use Renesans\TwoFactor\TwoFactorChallengeMiddleware;
use Renesans\TwoFactor\TwoFactorException;
use Renesans\TwoFactor\TwoFactorLoginService;
use Renesans\TwoFactor\TwoFactorManager;
use Renesans\TwoFactor\TwoFactorNotEnabledException;
use Renesans\TwoFactor\TwoFactorOptions;

final class ChallengeAndLoginTest extends TestCase
{
    use TwoFactorTestSupport;

    private int $now = 1000;

    private Closure $clock;

    private PasswordHasher $hasher;

    private TwoFactorOptions $options;

    private InMemoryTwoFactorStore $twoFactorStore;

    private InMemoryRecoveryCodeStore $recoveryStore;

    private TotpManager $totpManager;

    private TwoFactorManager $twoFactor;

    private TwoFactorChallengeManager $challenges;

    private TwoFactorLoginService $loginService;

    private InMemoryUserProvider $provider;

    private RememberMeManager $rememberMe;

    private InMemoryRememberTokenStore $rememberStore;

    private AuthManager $auth;

    private SessionManager $sessionManager;

    protected function setUp(): void
    {
        $this->now = 1000;
        $this->clock = $this->clock($this->now);
        $this->hasher = $this->fastHasher();
        $this->options = new TwoFactorOptions(clock: $this->clock);
        $this->twoFactorStore = new InMemoryTwoFactorStore();
        $recoveryCodeManager = new RecoveryCodeManager($this->hasher, $this->options->recoveryOptions());
        $this->recoveryStore = new InMemoryRecoveryCodeStore($recoveryCodeManager);
        $this->totpManager = new TotpManager(
            new Totp(clock: $this->clock),
            new InMemoryTimeStepStore($this->clock),
            $this->clock,
        );
        $this->twoFactor = new TwoFactorManager(
            $this->options,
            $this->twoFactorStore,
            $this->recoveryStore,
            $this->totpManager,
            $recoveryCodeManager,
        );
        $this->challenges = new TwoFactorChallengeManager($this->options);
        $this->loginService = new TwoFactorLoginService($this->twoFactor, $this->challenges);

        $this->provider = new InMemoryUserProvider();
        $this->provider->add(
            new GenericUser('user-1', $this->hasher->hash('Secret123'), ['user'], [], ['email' => 'alice@example.com']),
            ['email' => 'alice@example.com'],
        );
        $this->provider->add(
            new GenericUser('user-2', $this->hasher->hash('Secret123'), ['user'], [], ['email' => 'bob@example.com']),
            ['email' => 'bob@example.com'],
        );

        $this->rememberStore = new InMemoryRememberTokenStore();
        $this->rememberMe = new RememberMeManager(
            $this->rememberStore,
            $this->provider,
            new RememberMeOptions(lifetime: 3600),
            $this->clock,
        );
        $this->auth = new AuthManager(
            new SessionGuard($this->provider),
            new PasswordAuthenticator($this->provider, $this->hasher),
            null,
            $this->rememberMe,
        );
        $this->sessionManager = new SessionManager(
            new InMemorySessionStore($this->clock),
            new SessionOptions(secure: false, gcProbability: 0),
            $this->clock,
        );
    }

    private function enrollAndConfirm(string $userId = 'user-1'): EnrollmentResult
    {
        $result = $this->twoFactor->beginEnrollment($userId, 'alice@example.com');
        self::assertTrue($this->twoFactor->confirmEnrollment($userId, $this->totpManager->code($result->secret, $this->now)));

        return $result;
    }

    private function newRequest(?CookieJar $jar = null): ServerRequestInterface
    {
        $base = new ServerRequest('GET', 'https://example.com/');
        $session = $this->sessionManager->start($base);

        return $base
            ->withAttribute(Session::class, $session)
            ->withAttribute(CookieJar::class, $jar ?? new CookieJar());
    }

    private function user(string $id = 'user-1'): \Renesans\Auth\UserInterface
    {
        $user = $this->provider->retrieveById($id);
        self::assertNotNull($user);

        return $user;
    }

    /**
     * @param Closure(ServerRequestInterface): ResponseInterface $callback
     */
    private function handler(Closure $callback): RequestHandlerInterface
    {
        return new class ($callback) implements RequestHandlerInterface {
            /**
             * @param Closure(ServerRequestInterface): ResponseInterface $callback
             */
            public function __construct(private readonly Closure $callback)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->callback)($request);
            }
        };
    }

    #[Test]
    public function startStoresPendingChallengeWithoutAuthenticating(): void
    {
        $this->enrollAndConfirm();
        $request = $this->newRequest();

        $challenge = $this->loginService->start($request, $this->user(), true);

        self::assertSame('user-1', $challenge->userId);
        self::assertTrue($challenge->remember);
        self::assertSame($this->now + $this->options->challengeTtl, $challenge->expiresAt);
        self::assertSame(0, $challenge->attempts);
        self::assertTrue($this->challenges->isPending($request));
        self::assertSame('user-1', $this->challenges->pendingUserId($request));
        self::assertSame('user-1', $this->loginService->pendingUserId($request));
        self::assertFalse($this->auth->check($request));
        self::assertNull($this->auth->user($request));

        $session = SessionMiddleware::sessionFromRequest($request);
        self::assertNotNull($session);
        self::assertFalse($session->has('auth.user_id'));
        self::assertSame(0, $this->rememberStore->count());
    }

    #[Test]
    public function startRejectsUserWithoutTwoFactor(): void
    {
        $request = $this->newRequest();

        $this->expectException(TwoFactorNotEnabledException::class);
        $this->loginService->start($request, $this->user('user-2'));
    }

    #[Test]
    public function verifyCodeWithoutChallengeReturnsNull(): void
    {
        $request = $this->newRequest();

        self::assertNull($this->loginService->verifyCode($request, '123456', $this->auth, $this->provider));
        self::assertFalse($this->auth->check($request));
        self::assertNull($this->loginService->pendingUserId($request));
    }

    #[Test]
    public function verifyCodeLogsInCompletesChallengeAndQueuesRememberCookie(): void
    {
        $result = $this->enrollAndConfirm();
        $this->now += 30;
        $jar = new CookieJar();
        $request = $this->newRequest($jar);
        $user = $this->user();
        $this->loginService->start($request, $user, true);
        $code = $this->totpManager->code($result->secret, $this->now);

        $loggedIn = $this->loginService->verifyCode($request, $code, $this->auth, $this->provider);

        self::assertNotNull($loggedIn);
        self::assertSame('user-1', $loggedIn->getAuthIdentifier());
        self::assertSame($user, $loggedIn);
        self::assertTrue($this->auth->check($request));
        self::assertSame('user-1', $this->auth->id($request));
        self::assertSame($user, $this->auth->user($request));
        self::assertNull($this->challenges->current($request));
        self::assertFalse($this->challenges->isPending($request));
        self::assertNull($this->challenges->pendingUserId($request));
        self::assertNull($this->loginService->pendingUserId($request));
        self::assertTrue($jar->has('renesans_remember'));
        self::assertSame(1, $this->rememberStore->count());

        $session = SessionMiddleware::sessionFromRequest($request);
        self::assertNotNull($session);
        self::assertSame('user-1', $session->get('auth.user_id'));
        self::assertTrue($session->isRegenerated());
    }

    #[Test]
    public function verifyCodeAcceptsRecoveryCodeAndConsumesIt(): void
    {
        $result = $this->enrollAndConfirm();
        $request = $this->newRequest();
        $this->loginService->start($request, $this->user());
        $recovery = strtolower(str_replace('-', ' - ', $result->recoveryCodes[0]));

        $loggedIn = $this->loginService->verifyCode($request, '  ' . $recovery . '  ', $this->auth, $this->provider);

        self::assertNotNull($loggedIn);
        self::assertSame('user-1', $loggedIn->getAuthIdentifier());
        self::assertTrue($this->auth->check($request));
        self::assertNull($this->challenges->current($request));
        self::assertSame(9, $this->twoFactor->remainingRecoveryCodes('user-1'));
        self::assertFalse($this->twoFactor->verifyRecoveryCode('user-1', $result->recoveryCodes[0]));
    }

    #[Test]
    public function wrongCodesIncrementAttemptsAndClearAfterLimit(): void
    {
        $result = $this->enrollAndConfirm();
        $this->now += 30;
        $request = $this->newRequest();
        $this->loginService->start($request, $this->user());
        $valid = $this->totpManager->code($result->secret, $this->now);
        $wrong = $valid === '000000' ? '111111' : '000000';

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            self::assertNull($this->loginService->verifyCode($request, $wrong, $this->auth, $this->provider));
            $challenge = $this->challenges->current($request);
            self::assertNotNull($challenge);
            self::assertSame($attempt, $challenge->attempts);
            self::assertTrue($this->challenges->isPending($request));
            self::assertSame('user-1', $this->challenges->pendingUserId($request));
            self::assertFalse($this->auth->check($request));
            self::assertFalse($this->challenges->current($request)?->isExhausted($this->options->maxAttempts) ?? true);
        }

        try {
            $this->loginService->verifyCode($request, $wrong, $this->auth, $this->provider);
            self::fail('Expected TooManyAttemptsException');
        } catch (TooManyAttemptsException) {
            $this->addToAssertionCount(1);
        }

        self::assertNull($this->challenges->current($request));
        self::assertFalse($this->challenges->isPending($request));
        self::assertNull($this->challenges->pendingUserId($request));
        self::assertFalse($this->auth->check($request));
        self::assertNull($this->loginService->verifyCode($request, $valid, $this->auth, $this->provider));
    }

    #[Test]
    public function expiredChallengeIsClearedAndThrows(): void
    {
        $result = $this->enrollAndConfirm();
        $request = $this->newRequest();
        $this->loginService->start($request, $this->user());
        $expiresAt = $this->now + $this->options->challengeTtl;

        $this->now = $expiresAt - 1;
        self::assertTrue($this->challenges->isPending($request));
        self::assertSame('user-1', $this->challenges->pendingUserId($request));

        $this->now = $expiresAt;
        self::assertNotNull($this->challenges->current($request));
        self::assertFalse($this->challenges->isPending($request));
        self::assertNull($this->challenges->pendingUserId($request));

        try {
            $this->loginService->verifyCode(
                $request,
                $this->totpManager->code($result->secret, $this->now),
                $this->auth,
                $this->provider,
            );
            self::fail('Expected ChallengeExpiredException');
        } catch (ChallengeExpiredException) {
            $this->addToAssertionCount(1);
        }

        self::assertNull($this->challenges->current($request));
        self::assertFalse($this->auth->check($request));
    }

    #[Test]
    public function exhaustedChallengeThrowsTooManyAttempts(): void
    {
        $request = $this->newRequest();

        try {
            $this->loginService->start($request, $this->user());
            self::fail('Expected TwoFactorNotEnabledException');
        } catch (TwoFactorNotEnabledException) {
            $this->addToAssertionCount(1);
        }

        $this->enrollAndConfirm();
        $session = SessionMiddleware::sessionFromRequest($request);
        self::assertNotNull($session);
        $store = new SessionTwoFactorChallengeStore();
        $store->put($request, new TwoFactorChallenge('user-1', false, $this->now + 300, $this->options->maxAttempts));

        try {
            $this->loginService->verifyCode($request, '123456', $this->auth, $this->provider);
            self::fail('Expected TooManyAttemptsException');
        } catch (TooManyAttemptsException) {
            $this->addToAssertionCount(1);
        }

        self::assertNull($store->get($request));
        self::assertFalse($this->auth->check($request));
    }

    #[Test]
    public function verifyCodeFailsWhenUserNoLongerExists(): void
    {
        $result = $this->twoFactor->beginEnrollment('ghost', 'ghost@example.com');
        self::assertTrue($this->twoFactor->confirmEnrollment('ghost', $this->totpManager->code($result->secret, $this->now)));
        $this->now += 30;
        $request = $this->newRequest();
        $challenge = $this->loginService->start($request, new GenericUser('ghost'));
        self::assertSame('ghost', $challenge->userId);
        $code = $this->totpManager->code($result->secret, $this->now);

        self::assertNull($this->loginService->verifyCode($request, $code, $this->auth, $this->provider));
        self::assertNull($this->challenges->current($request));
        self::assertFalse($this->auth->check($request));
    }

    #[Test]
    public function cancelClearsPendingChallenge(): void
    {
        $this->enrollAndConfirm();
        $request = $this->newRequest();
        $this->loginService->start($request, $this->user());
        self::assertTrue($this->challenges->isPending($request));

        $this->loginService->cancel($request);

        self::assertNull($this->challenges->current($request));
        self::assertNull($this->loginService->pendingUserId($request));
    }

    #[Test]
    public function challengeManagerHandlesLifecycleAndAttempts(): void
    {
        $session = new Session('sess');
        $request = $this->request($session);
        $manager = new TwoFactorChallengeManager($this->options);

        $challenge = $manager->begin($request, 'user-1', true);
        self::assertSame('user-1', $challenge->userId);
        self::assertTrue($challenge->remember);
        self::assertSame($this->now + 300, $challenge->expiresAt);
        self::assertSame(0, $challenge->attempts);
        $current = $manager->current($request);
        self::assertNotNull($current);
        self::assertSame('user-1', $current->userId);
        self::assertTrue($current->remember);
        self::assertSame($challenge->toArray(), $current->toArray());
        self::assertTrue($manager->isPending($request));
        self::assertSame('user-1', $manager->pendingUserId($request));

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $updated = $manager->recordFailure($request);
            self::assertNotNull($updated);
            self::assertSame($attempt, $updated->attempts);
            self::assertTrue($manager->isPending($request));
        }

        self::assertNull($manager->recordFailure($request));
        self::assertNull($manager->current($request));
        self::assertFalse($manager->isPending($request));
        self::assertNull($manager->recordFailure($request));

        $manager->begin($request, 'user-2');
        $manager->complete($request);
        self::assertNull($manager->current($request));
        $manager->begin($request, 'user-2');
        $manager->clear($request);
        self::assertNull($manager->current($request));
    }

    #[Test]
    public function challengeExpiresAndValidatesStoredData(): void
    {
        $session = new Session('sess');
        $request = $this->request($session);
        $manager = new TwoFactorChallengeManager($this->options);

        $manager->begin($request, 'user-1');
        $this->now += 300;

        self::assertNotNull($manager->current($request));
        self::assertFalse($manager->isPending($request));
        self::assertNull($manager->pendingUserId($request));

        $session->set('auth.two_factor_challenge', ['userId' => 123]);
        self::assertNull($manager->current($request));

        $session->set('auth.two_factor_challenge', 'invalid');
        self::assertNull($manager->current($request));
    }

    #[Test]
    public function sessionStoreRequiresSessionAndSupportsCustomKey(): void
    {
        $store = new SessionTwoFactorChallengeStore();
        $requestWithoutSession = new ServerRequest('GET', 'https://example.com/');

        self::assertNull($store->get($requestWithoutSession));
        $store->remove($requestWithoutSession);

        try {
            $store->put($requestWithoutSession, new TwoFactorChallenge('user-1', false, 100));
            self::fail('Expected TwoFactorException');
        } catch (TwoFactorException) {
            $this->addToAssertionCount(1);
        }

        $manager = new TwoFactorChallengeManager($this->options, $store);
        try {
            $manager->begin($requestWithoutSession, 'user-1');
            self::fail('Expected TwoFactorException');
        } catch (TwoFactorException) {
            $this->addToAssertionCount(1);
        }

        $session = new Session('sess');
        $request = $this->request($session);
        $customStore = new SessionTwoFactorChallengeStore('custom.two_factor');
        $customManager = new TwoFactorChallengeManager($this->options, $customStore);

        self::assertSame('auth.two_factor_challenge', $store->sessionKey());
        self::assertSame('custom.two_factor', $customStore->sessionKey());
        $customManager->begin($request, 'user-1');
        self::assertNull($manager->current($request));
        self::assertNotNull($customManager->current($request));
        self::assertNotNull($session->get('custom.two_factor'));

        try {
            new SessionTwoFactorChallengeStore('');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            new SessionTwoFactorChallengeStore("bad\0key");
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function challengeValueObjectValidatesAndSerializes(): void
    {
        $challenge = new TwoFactorChallenge('user-1', true, 1000, 2);
        $next = $challenge->withAttempt();

        self::assertFalse($challenge->isExpired(999));
        self::assertTrue($challenge->isExpired(1000));
        self::assertTrue($challenge->isExpired(1001));
        self::assertTrue($challenge->isExhausted(2));
        self::assertFalse($challenge->isExhausted(3));
        self::assertSame(3, $next->attempts);
        self::assertSame(2, $challenge->attempts);
        self::assertSame($challenge->toArray(), TwoFactorChallenge::fromArray($challenge->toArray())?->toArray());

        foreach (
            [
                ['userId' => 123, 'remember' => false, 'expiresAt' => 10, 'attempts' => 0],
                ['userId' => 'user', 'remember' => 'no', 'expiresAt' => 10, 'attempts' => 0],
                ['userId' => 'user', 'remember' => false, 'expiresAt' => '10', 'attempts' => 0],
                ['userId' => 'user', 'remember' => false, 'expiresAt' => 10, 'attempts' => '0'],
                ['userId' => '', 'remember' => false, 'expiresAt' => 10, 'attempts' => 0],
                ['userId' => 'user', 'remember' => false, 'expiresAt' => -1, 'attempts' => 0],
                ['userId' => 'user', 'remember' => false, 'expiresAt' => 10, 'attempts' => -1],
                [],
            ] as $raw
        ) {
            self::assertNull(TwoFactorChallenge::fromArray($raw));
        }

        foreach (
            [
                static fn () => new TwoFactorChallenge('', false, 10),
                static fn () => new TwoFactorChallenge('user', false, -1),
                static fn () => new TwoFactorChallenge('user', false, 10, -1),
            ] as $operation
        ) {
            try {
                $operation();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function middlewareRequiresActiveChallenge(): void
    {
        $session = new Session('sess');
        $request = $this->request($session);
        $middleware = new TwoFactorChallengeMiddleware($this->challenges);
        $handler = $this->handler(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $response = $middleware->process($request, $handler);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Two-factor challenge required', (string) $response->getBody());
        $this->addToAssertionCount(1);

        $this->challenges->begin($request, 'user-1');
        $ok = $middleware->process($request, $handler);
        self::assertSame(200, $ok->getStatusCode());
        self::assertSame('ok', (string) $ok->getBody());

        $customResponse = new Response(409, [], 'custom');
        $customMiddleware = new TwoFactorChallengeMiddleware($this->challenges, $customResponse);
        self::assertSame($customResponse, $customMiddleware->process($this->request(new Session('other')), $handler));

        $callableMiddleware = new TwoFactorChallengeMiddleware(
            $this->challenges,
            static fn (ServerRequestInterface $req): ResponseInterface => new Response(403, [], 'callback'),
        );
        $callbackResponse = $callableMiddleware->process($this->request(new Session('other')), $handler);
        self::assertSame(403, $callbackResponse->getStatusCode());
        self::assertSame('callback', (string) $callbackResponse->getBody());

        $invalidMiddleware = new TwoFactorChallengeMiddleware(
            $this->challenges,
            static fn (): string => 'invalid',
        );
        $this->expectException(TwoFactorException::class);
        $invalidMiddleware->process($this->request(new Session('other')), $handler);
    }

    #[Test]
    public function middlewareClearsExpiredAndExhaustedChallenges(): void
    {
        $session = new Session('sess');
        $request = $this->request($session);
        $store = new SessionTwoFactorChallengeStore();
        $manager = new TwoFactorChallengeManager($this->options, $store);
        $middleware = new TwoFactorChallengeMiddleware($manager);
        $handler = $this->handler(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $manager->begin($request, 'user-1');
        $this->now += 300;
        $response = $middleware->process($request, $handler);
        self::assertSame(401, $response->getStatusCode());
        self::assertNull($store->get($request));

        $store->put($request, new TwoFactorChallenge('user-1', false, $this->now + 100, $this->options->maxAttempts));
        $response = $middleware->process($request, $handler);
        self::assertSame(401, $response->getStatusCode());
        self::assertNull($store->get($request));
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function requireAliasMiddlewareWorks(): void
    {
        $session = new Session('sess');
        $request = $this->request($session);
        $middleware = new RequireTwoFactorChallengeMiddleware($this->challenges);
        $handler = $this->handler(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        self::assertSame(401, $middleware->process($request, $handler)->getStatusCode());
        $this->challenges->begin($request, 'user-1');
        self::assertSame(200, $middleware->process($request, $handler)->getStatusCode());
    }

    #[Test]
    public function loginServiceUsesSessionMiddlewareSession(): void
    {
        $this->enrollAndConfirm();
        $this->now += 30;
        $sessionStore = new InMemorySessionStore($this->clock);
        $sessionManager = new SessionManager(
            $sessionStore,
            new SessionOptions(secure: false, gcProbability: 0),
            $this->clock,
        );
        $sessionMiddleware = new SessionMiddleware($sessionManager);
        $cookieJar = new CookieJar();
        $request = new ServerRequest('GET', 'https://example.com/login')
            ->withAttribute(CookieJar::class, $cookieJar);
        $code = $this->totpManager->code($this->twoFactorStore->getSecret('user-1') ?? '', $this->now);
        $result = null;

        $handler = $this->handler(function (ServerRequestInterface $req) use (&$result, $code): ResponseInterface {
            $this->loginService->start($req, $this->user(), true);
            $result = $this->loginService->verifyCode($req, $code, $this->auth, $this->provider);

            return new Response(200, [], 'ok');
        });

        $response = $sessionMiddleware->process($request, $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull($result);
        self::assertSame('user-1', $result->getAuthIdentifier());
        self::assertGreaterThan(0, count($response->getHeader('Set-Cookie')));
        self::assertTrue($cookieJar->has('renesans_remember'));
        self::assertSame(1, $sessionStore->count());
    }
}
