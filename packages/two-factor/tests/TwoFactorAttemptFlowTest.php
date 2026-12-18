<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use Closure;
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
use Renesans\Auth\UserInterface;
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
use Renesans\TwoFactor\Tests\Support\TwoFactorTestSupport;
use Renesans\TwoFactor\TooManyAttemptsException;
use Renesans\TwoFactor\Totp;
use Renesans\TwoFactor\TotpManager;
use Renesans\TwoFactor\TwoFactorAttemptResult;
use Renesans\TwoFactor\TwoFactorChallengeManager;
use Renesans\TwoFactor\TwoFactorChallengeMiddleware;
use Renesans\TwoFactor\TwoFactorException;
use Renesans\TwoFactor\TwoFactorLoginService;
use Renesans\TwoFactor\TwoFactorManager;
use Renesans\TwoFactor\TwoFactorOptions;

final class TwoFactorAttemptFlowTest extends TestCase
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

    private PasswordAuthenticator $authenticator;

    private InMemoryUserProvider $provider;

    private InMemoryRememberTokenStore $rememberStore;

    private RememberMeManager $rememberMe;

    private AuthManager $auth;

    private SessionManager $sessionManager;

    private TwoFactorLoginService $loginService;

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

        $this->provider = new InMemoryUserProvider();
        $this->provider->add(
            new GenericUser('user-1', $this->hasher->hash('Secret123'), ['user'], [], ['email' => 'alice@example.com']),
            ['email' => 'alice@example.com'],
        );
        $this->provider->add(
            new GenericUser('user-2', $this->hasher->hash('Secret123'), ['user'], [], ['email' => 'bob@example.com']),
            ['email' => 'bob@example.com'],
        );

        $this->authenticator = new PasswordAuthenticator($this->provider, $this->hasher);
        $this->rememberStore = new InMemoryRememberTokenStore();
        $this->rememberMe = new RememberMeManager(
            $this->rememberStore,
            $this->provider,
            new RememberMeOptions(lifetime: 3600),
            $this->clock,
        );
        $this->auth = new AuthManager(
            new SessionGuard($this->provider),
            $this->authenticator,
            null,
            $this->rememberMe,
        );
        $this->sessionManager = new SessionManager(
            new InMemorySessionStore($this->clock),
            new SessionOptions(secure: false, gcProbability: 0),
            $this->clock,
        );
        $this->loginService = new TwoFactorLoginService(
            $this->twoFactor,
            $this->challenges,
            $this->authenticator,
            $this->auth,
        );
    }

    private function enrollAndConfirm(string $userId = 'user-1', string $account = 'alice@example.com'): EnrollmentResult
    {
        $result = $this->twoFactor->beginEnrollment($userId, $account);
        self::assertTrue($this->twoFactor->confirmEnrollment($userId, $this->totpManager->code($result->secret, $this->now)));

        return $result;
    }

    private function newRequest(?CookieJar $jar = null): ServerRequestInterface
    {
        $base = new ServerRequest('GET', 'https://example.com/login');
        $session = $this->sessionManager->start($base);

        return $base
            ->withAttribute(Session::class, $session)
            ->withAttribute(CookieJar::class, $jar ?? new CookieJar());
    }

    private function session(ServerRequestInterface $request): Session
    {
        $session = SessionMiddleware::sessionFromRequest($request);
        self::assertNotNull($session);

        return $session;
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
    public function attemptWithoutTwoFactorAuthenticatesImmediately(): void
    {
        $jar = new CookieJar();
        $request = $this->newRequest($jar);

        $result = $this->loginService->attempt(
            $request,
            ['email' => 'bob@example.com', 'password' => 'Secret123'],
            true,
        );

        self::assertInstanceOf(TwoFactorAttemptResult::class, $result);
        self::assertSame(TwoFactorAttemptResult::STATUS_AUTHENTICATED, $result->status);
        self::assertTrue($result->isAuthenticated());
        self::assertFalse($result->isFailed());
        self::assertFalse($result->isChallengeRequired());
        self::assertNotNull($result->user);
        self::assertSame('user-2', $result->user->getAuthIdentifier());
        self::assertNull($result->challenge);
        self::assertTrue($this->auth->check($request));
        self::assertSame('user-2', $this->auth->id($request));
        self::assertSame('user-2', $this->session($request)->get('auth.user_id'));
        self::assertNull($this->challenges->current($request));
        self::assertTrue($jar->has('renesans_remember'));
        self::assertSame(1, $this->rememberStore->count());
    }

    #[Test]
    public function attemptWithoutTwoFactorWithoutRememberDoesNotQueueCookie(): void
    {
        $jar = new CookieJar();
        $request = $this->newRequest($jar);

        $result = $this->loginService->attempt(
            $request,
            ['email' => 'bob@example.com', 'password' => 'Secret123'],
        );

        self::assertTrue($result->isAuthenticated());
        self::assertTrue($this->auth->check($request));
        self::assertFalse($jar->has('renesans_remember'));
        self::assertSame(0, $this->rememberStore->count());
    }

    #[Test]
    public function attemptWithInvalidCredentialsFailsWithoutSideEffects(): void
    {
        $jar = new CookieJar();

        foreach (
            [
                ['email' => 'bob@example.com', 'password' => 'wrong'],
                ['email' => 'missing@example.com', 'password' => 'Secret123'],
                ['email' => 'bob@example.com'],
                ['email' => 'bob@example.com', 'password' => ''],
            ] as $credentials
        ) {
            $request = $this->newRequest($jar);
            $result = $this->loginService->attempt($request, $credentials, true);

            self::assertSame(TwoFactorAttemptResult::STATUS_FAILED, $result->status);
            self::assertTrue($result->isFailed());
            self::assertNull($result->user);
            self::assertNull($result->challenge);
            self::assertFalse($this->auth->check($request));
            self::assertFalse($this->session($request)->has('auth.user_id'));
            self::assertNull($this->challenges->current($request));
        }

        self::assertFalse($jar->has('renesans_remember'));
        self::assertSame(0, $this->rememberStore->count());
    }

    #[Test]
    public function attemptWithTwoFactorCreatesPendingChallengeWithoutAuthentication(): void
    {
        $this->enrollAndConfirm();
        $jar = new CookieJar();
        $request = $this->newRequest($jar);

        $result = $this->loginService->attempt(
            $request,
            ['email' => 'alice@example.com', 'password' => 'Secret123'],
            true,
        );

        self::assertSame(TwoFactorAttemptResult::STATUS_CHALLENGE_REQUIRED, $result->status);
        self::assertTrue($result->isChallengeRequired());
        self::assertFalse($result->isAuthenticated());
        self::assertNull($result->user);
        self::assertNotNull($result->challenge);
        self::assertSame('user-1', $result->challenge->userId);
        self::assertTrue($result->challenge->remember);
        self::assertSame($this->now + $this->options->challengeTtl, $result->challenge->expiresAt);
        self::assertSame(0, $result->challenge->attempts);
        self::assertFalse($this->auth->check($request));
        self::assertNull($this->auth->user($request));
        self::assertFalse($this->session($request)->has('auth.user_id'));
        self::assertFalse($this->session($request)->isRegenerated());
        self::assertFalse($jar->has('renesans_remember'));
        self::assertSame(0, $this->rememberStore->count());
        self::assertTrue($this->challenges->isPending($request));
        self::assertSame('user-1', $this->loginService->pendingUserId($request));

        $middleware = new TwoFactorChallengeMiddleware($this->challenges);
        $response = $middleware->process(
            $request,
            $this->handler(static fn (): ResponseInterface => new Response(200, [], 'ok')),
        );
        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function verifyCodeAfterAttemptLogsInWithRemember(): void
    {
        $result = $this->enrollAndConfirm();
        $this->now += 30;
        $jar = new CookieJar();
        $request = $this->newRequest($jar);

        $attempt = $this->loginService->attempt(
            $request,
            ['email' => 'alice@example.com', 'password' => 'Secret123'],
            true,
        );
        self::assertTrue($attempt->isChallengeRequired());
        self::assertFalse($this->auth->check($request));

        $code = $this->totpManager->code($result->secret, $this->now);
        $loggedIn = $this->loginService->verifyCode($request, $code, $this->auth, $this->provider);

        self::assertInstanceOf(UserInterface::class, $loggedIn);
        self::assertSame('user-1', $loggedIn->getAuthIdentifier());
        self::assertTrue($this->auth->check($request));
        self::assertSame('user-1', $this->auth->id($request));
        self::assertSame('user-1', $this->session($request)->get('auth.user_id'));
        self::assertTrue($this->session($request)->isRegenerated());
        self::assertNull($this->challenges->current($request));
        self::assertNull($this->loginService->pendingUserId($request));
        self::assertTrue($jar->has('renesans_remember'));
        self::assertSame(1, $this->rememberStore->count());

        $middleware = new TwoFactorChallengeMiddleware($this->challenges);
        $response = $middleware->process(
            $request,
            $this->handler(static fn (): ResponseInterface => new Response(200, [], 'ok')),
        );
        self::assertSame(401, $response->getStatusCode());
    }

    #[Test]
    public function wrongCodesIncrementAttemptsAndClearAfterLimit(): void
    {
        $result = $this->enrollAndConfirm();
        $this->now += 30;
        $request = $this->newRequest();
        $attempt = $this->loginService->attempt(
            $request,
            ['email' => 'alice@example.com', 'password' => 'Secret123'],
            true,
        );
        self::assertTrue($attempt->isChallengeRequired());
        $valid = $this->totpManager->code($result->secret, $this->now);
        $wrong = $valid === '000000' ? '111111' : '000000';

        for ($attemptNumber = 1; $attemptNumber <= 4; $attemptNumber++) {
            self::assertNull($this->loginService->verifyCode($request, $wrong, $this->auth, $this->provider));
            $challenge = $this->challenges->current($request);
            self::assertNotNull($challenge);
            self::assertSame($attemptNumber, $challenge->attempts);
            self::assertSame($this->now + $this->options->challengeTtl, $challenge->expiresAt);
            self::assertTrue($this->challenges->isPending($request));
            self::assertFalse($this->auth->check($request));
        }

        try {
            $this->loginService->verifyCode($request, $wrong, $this->auth, $this->provider);
            self::fail('Expected TooManyAttemptsException');
        } catch (TooManyAttemptsException) {
            $this->addToAssertionCount(1);
        }

        self::assertNull($this->challenges->current($request));
        self::assertFalse($this->auth->check($request));
        self::assertNull($this->loginService->verifyCode($request, $valid, $this->auth, $this->provider));
        self::assertFalse($this->auth->check($request));
    }

    #[Test]
    public function verifyCodeConsumesRecoveryCode(): void
    {
        $result = $this->enrollAndConfirm();
        $request = $this->newRequest();
        $attempt = $this->loginService->attempt(
            $request,
            ['email' => 'alice@example.com', 'password' => 'Secret123'],
        );
        self::assertTrue($attempt->isChallengeRequired());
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
    public function recoveryCodeCannotBeReusedAcrossAttempts(): void
    {
        $result = $this->enrollAndConfirm();
        $firstRequest = $this->newRequest();
        $this->loginService->attempt(
            $firstRequest,
            ['email' => 'alice@example.com', 'password' => 'Secret123'],
        );
        self::assertNotNull($this->loginService->verifyCode(
            $firstRequest,
            $result->recoveryCodes[0],
            $this->auth,
            $this->provider,
        ));
        self::assertSame(9, $this->twoFactor->remainingRecoveryCodes('user-1'));

        $secondRequest = $this->newRequest();
        $attempt = $this->loginService->attempt(
            $secondRequest,
            ['email' => 'alice@example.com', 'password' => 'Secret123'],
        );
        self::assertTrue($attempt->isChallengeRequired());

        self::assertNull($this->loginService->verifyCode(
            $secondRequest,
            $result->recoveryCodes[0],
            $this->auth,
            $this->provider,
        ));
        self::assertFalse($this->auth->check($secondRequest));
        $challenge = $this->challenges->current($secondRequest);
        self::assertNotNull($challenge);
        self::assertSame(1, $challenge->attempts);
        self::assertSame(9, $this->twoFactor->remainingRecoveryCodes('user-1'));
    }

    #[Test]
    public function expiredChallengeIsClearedAndThrows(): void
    {
        $result = $this->enrollAndConfirm();
        $request = $this->newRequest();
        $this->loginService->attempt(
            $request,
            ['email' => 'alice@example.com', 'password' => 'Secret123'],
        );
        $this->now += $this->options->challengeTtl;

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
    public function verifyBeforeAttemptReturnsNullAndDoesNotAuthenticate(): void
    {
        $result = $this->enrollAndConfirm();
        $this->now += 30;
        $request = $this->newRequest();

        self::assertNull($this->loginService->verifyCode(
            $request,
            $this->totpManager->code($result->secret, $this->now),
            $this->auth,
            $this->provider,
        ));
        self::assertFalse($this->auth->check($request));
        self::assertNull($this->challenges->current($request));

        $attempt = $this->loginService->attempt(
            $request,
            ['email' => 'alice@example.com', 'password' => 'Secret123'],
        );
        self::assertTrue($attempt->isChallengeRequired());
    }

    #[Test]
    public function repeatedVerifyAfterSuccessReturnsNull(): void
    {
        $result = $this->enrollAndConfirm();
        $this->now += 30;
        $jar = new CookieJar();
        $request = $this->newRequest($jar);
        $this->loginService->attempt(
            $request,
            ['email' => 'alice@example.com', 'password' => 'Secret123'],
            true,
        );
        $code = $this->totpManager->code($result->secret, $this->now);

        self::assertNotNull($this->loginService->verifyCode($request, $code, $this->auth, $this->provider));
        self::assertNull($this->loginService->verifyCode($request, $code, $this->auth, $this->provider));
        self::assertTrue($this->auth->check($request));
        self::assertNull($this->challenges->current($request));
        self::assertSame(1, $this->rememberStore->count());
        self::assertTrue($jar->has('renesans_remember'));
    }

    #[Test]
    public function attemptRequiresAuthenticatorAndAuthManager(): void
    {
        $legacyService = new TwoFactorLoginService($this->twoFactor, $this->challenges);
        $request = $this->newRequest();

        try {
            $legacyService->attempt($request, ['email' => 'bob@example.com', 'password' => 'Secret123']);
            self::fail('Expected TwoFactorException');
        } catch (TwoFactorException) {
            $this->addToAssertionCount(1);
        }

        $this->enrollAndConfirm();
        $challenge = $legacyService->start($request, $this->provider->retrieveById('user-1') ?? new GenericUser('user-1'));
        self::assertSame('user-1', $challenge->userId);
    }

    #[Test]
    public function attemptAndVerifyWorkThroughSessionMiddleware(): void
    {
        $result = $this->enrollAndConfirm();
        $this->now += 30;
        $sessionStore = new InMemorySessionStore($this->clock);
        $sessionManager = new SessionManager(
            $sessionStore,
            new SessionOptions(secure: false, gcProbability: 0),
            $this->clock,
        );
        $sessionMiddleware = new SessionMiddleware($sessionManager);
        $cookieJar = new CookieJar();
        $request = new ServerRequest('POST', 'https://example.com/login')
            ->withAttribute(CookieJar::class, $cookieJar);
        $loggedIn = null;

        $handler = $this->handler(function (ServerRequestInterface $req) use (&$loggedIn, $result): ResponseInterface {
            $attempt = $this->loginService->attempt(
                $req,
                ['email' => 'alice@example.com', 'password' => 'Secret123'],
                true,
            );

            if (!$attempt->isChallengeRequired()) {
                $this->fail('Expected pending two-factor challenge');
            }

            $code = $this->totpManager->code($result->secret, $this->now);
            $loggedIn = $this->loginService->verifyCode($req, $code, $this->auth, $this->provider);

            return new Response(200, [], 'ok');
        });

        $response = $sessionMiddleware->process($request, $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull($loggedIn);
        self::assertSame('user-1', $loggedIn->getAuthIdentifier());
        self::assertGreaterThan(0, count($response->getHeader('Set-Cookie')));
        self::assertTrue($cookieJar->has('renesans_remember'));
        self::assertSame(1, $sessionStore->count());
    }
}
