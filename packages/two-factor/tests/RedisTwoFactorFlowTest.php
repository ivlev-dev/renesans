<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use PHPUnit\Framework\Attributes\Test;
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
use Renesans\Encryption\Encrypter;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\Session;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionOptions;
use Renesans\TwoFactor\ChallengeExpiredException;
use Renesans\TwoFactor\RedisRecoveryCodeStore;
use Renesans\TwoFactor\RedisTimeStepStore;
use Renesans\TwoFactor\RedisTwoFactorStore;
use Renesans\TwoFactor\RecoveryCodeManager;
use Renesans\TwoFactor\Tests\Support\RedisTwoFactorTestCase;
use Renesans\TwoFactor\Tests\Support\TwoFactorTestSupport;
use Renesans\TwoFactor\Totp;
use Renesans\TwoFactor\TotpManager;
use Renesans\TwoFactor\TwoFactorChallengeManager;
use Renesans\TwoFactor\TwoFactorChallengeMiddleware;
use Renesans\TwoFactor\TwoFactorLoginService;
use Renesans\TwoFactor\TwoFactorManager;
use Renesans\TwoFactor\TwoFactorOptions;

final class RedisTwoFactorFlowTest extends RedisTwoFactorTestCase
{
    use TwoFactorTestSupport;

    #[Test]
    public function fullLoginFlowWorksWithRedisStores(): void
    {
        $this->runInCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $hasher = $this->fastHasher();
            $options = new TwoFactorOptions(clock: $clock);
            $client = $this->createClient();
            $encrypter = Encrypter::fromSecret('renesans-two-factor-flow-test-secret-0123456789', 'test-key');
            $twoFactorStore = new RedisTwoFactorStore(
                $client,
                $this->keyPrefix . 'factor:',
                $clock,
                static fn (string $plaintext, string $aad): string => $encrypter->encrypt($plaintext, $aad),
                static fn (string $payload, string $aad): string => $encrypter->decrypt($payload, $aad),
            );
            $recoveryManager = new RecoveryCodeManager($hasher, $options->recoveryOptions());
            $recoveryStore = new RedisRecoveryCodeStore($client, $recoveryManager, $this->keyPrefix . 'recovery:');
            $timeStepStore = new RedisTimeStepStore($client, $this->keyPrefix . 'time_step:', $clock);
            $totpManager = new TotpManager(new Totp(clock: $clock), $timeStepStore, $clock);
            $twoFactor = new TwoFactorManager(
                $options,
                $twoFactorStore,
                $recoveryStore,
                $totpManager,
                $recoveryManager,
            );
            $challenges = new TwoFactorChallengeManager($options);
            $provider = new InMemoryUserProvider();
            $provider->add(
                new GenericUser('user-1', $hasher->hash('Secret123'), ['user'], [], ['email' => 'alice@example.com']),
                ['email' => 'alice@example.com'],
            );
            $provider->add(
                new GenericUser('user-2', $hasher->hash('Secret123'), ['user'], [], ['email' => 'bob@example.com']),
                ['email' => 'bob@example.com'],
            );
            $authenticator = new PasswordAuthenticator($provider, $hasher);
            $rememberStore = new InMemoryRememberTokenStore();
            $rememberMe = new RememberMeManager(
                $rememberStore,
                $provider,
                new RememberMeOptions(lifetime: 3600),
                $clock,
            );
            $auth = new AuthManager(
                new SessionGuard($provider),
                $authenticator,
                null,
                $rememberMe,
            );
            $sessionManager = new SessionManager(
                new InMemorySessionStore($clock),
                new SessionOptions(secure: false, gcProbability: 0),
                $clock,
            );
            $loginService = new TwoFactorLoginService($twoFactor, $challenges, $authenticator, $auth);
            $newRequest = static function (CookieJar $jar) use ($sessionManager): ServerRequestInterface {
                $base = new ServerRequest('POST', 'https://example.com/login');

                return $base
                    ->withAttribute(Session::class, $sessionManager->start($base))
                    ->withAttribute(CookieJar::class, $jar);
            };
            $handler = new class () implements RequestHandlerInterface {
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return new Response(200, [], 'ok');
                }
            };

            $enrollment = $twoFactor->beginEnrollment('user-1', 'alice@example.com');
            self::assertTrue($twoFactor->confirmEnrollment(
                'user-1',
                $totpManager->code($enrollment->secret, $now),
            ));
            self::assertTrue($twoFactor->status('user-1'));
            self::assertFalse($twoFactor->status('user-2'));
            self::assertSame(10, $twoFactor->remainingRecoveryCodes('user-1'));

            $bobRequest = $newRequest(new CookieJar());
            $bobResult = $loginService->attempt(
                $bobRequest,
                ['email' => 'bob@example.com', 'password' => 'Secret123'],
            );
            self::assertTrue($bobResult->isAuthenticated());
            self::assertTrue($auth->check($bobRequest));

            $jar = new CookieJar();
            $request = $newRequest($jar);
            $attempt = $loginService->attempt(
                $request,
                ['email' => 'alice@example.com', 'password' => 'Secret123'],
                true,
            );
            self::assertTrue($attempt->isChallengeRequired());
            self::assertFalse($auth->check($request));
            self::assertSame(0, $rememberStore->count());
            self::assertSame(200, (new TwoFactorChallengeMiddleware($challenges))->process($request, $handler)->getStatusCode());

            self::assertNull($loginService->verifyCode($request, '000000', $auth, $provider));
            self::assertFalse($auth->check($request));
            self::assertSame(1, $challenges->current($request)?->attempts);

            $now += 30;
            $code = $totpManager->code($enrollment->secret, $now);
            $loggedIn = $loginService->verifyCode($request, $code, $auth, $provider);
            self::assertNotNull($loggedIn);
            self::assertSame('user-1', $loggedIn->getAuthIdentifier());
            self::assertTrue($auth->check($request));
            self::assertNull($challenges->current($request));
            self::assertTrue($jar->has('renesans_remember'));
            self::assertSame(1, $rememberStore->count());

            $recoveryRequest = $newRequest(new CookieJar());
            $recoveryAttempt = $loginService->attempt(
                $recoveryRequest,
                ['email' => 'alice@example.com', 'password' => 'Secret123'],
            );
            self::assertTrue($recoveryAttempt->isChallengeRequired());
            $recoveryLogin = $loginService->verifyCode(
                $recoveryRequest,
                $enrollment->recoveryCodes[0],
                $auth,
                $provider,
            );
            self::assertNotNull($recoveryLogin);
            self::assertSame('user-1', $recoveryLogin->getAuthIdentifier());
            self::assertTrue($auth->check($recoveryRequest));
            self::assertSame(9, $twoFactor->remainingRecoveryCodes('user-1'));
            self::assertFalse($twoFactor->verifyRecoveryCode('user-1', $enrollment->recoveryCodes[0]));

            $expiredRequest = $newRequest(new CookieJar());
            self::assertTrue($loginService->attempt(
                $expiredRequest,
                ['email' => 'alice@example.com', 'password' => 'Secret123'],
            )->isChallengeRequired());
            $now += $options->challengeTtl;

            try {
                $loginService->verifyCode($expiredRequest, $code, $auth, $provider);
                self::fail('Expected ChallengeExpiredException');
            } catch (ChallengeExpiredException) {
                $this->addToAssertionCount(1);
            }

            self::assertNull($challenges->current($expiredRequest));
            self::assertFalse($auth->check($expiredRequest));
        });
    }

    #[Test]
    public function recoveryRetryKeepsCodesAndExpiredChallengeClearsOnRedis(): void
    {
        $this->runInCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $hasher = $this->fastHasher();
            $options = new TwoFactorOptions(clock: $clock, recoveryCount: 4);
            $client = $this->createClient();
            $encrypter = Encrypter::fromSecret('renesans-two-factor-flow-test-secret-0123456789', 'test-key');
            $twoFactorStore = new RedisTwoFactorStore(
                $client,
                $this->keyPrefix . 'factor:',
                $clock,
                static fn (string $plaintext, string $aad): string => $encrypter->encrypt($plaintext, $aad),
                static fn (string $payload, string $aad): string => $encrypter->decrypt($payload, $aad),
            );
            $recoveryManager = new RecoveryCodeManager($hasher, $options->recoveryOptions());
            $recoveryStore = new RedisRecoveryCodeStore($client, $recoveryManager, $this->keyPrefix . 'recovery:');
            $timeStepStore = new RedisTimeStepStore($client, $this->keyPrefix . 'time_step:', $clock);
            $totpManager = new TotpManager(new Totp(clock: $clock), $timeStepStore, $clock);
            $twoFactor = new TwoFactorManager(
                $options,
                $twoFactorStore,
                $recoveryStore,
                $totpManager,
                $recoveryManager,
            );
            $challenges = new TwoFactorChallengeManager($options);
            $provider = new InMemoryUserProvider();
            $provider->add(
                new GenericUser('user-1', $hasher->hash('Secret123'), ['user'], [], ['email' => 'alice@example.com']),
                ['email' => 'alice@example.com'],
            );
            $authenticator = new PasswordAuthenticator($provider, $hasher);
            $auth = new AuthManager(new SessionGuard($provider), $authenticator);
            $sessionManager = new SessionManager(
                new InMemorySessionStore($clock),
                new SessionOptions(secure: false, gcProbability: 0),
                $clock,
            );
            $loginService = new TwoFactorLoginService($twoFactor, $challenges, $authenticator, $auth);
            $enrollment = $twoFactor->beginEnrollment('user-1', 'alice@example.com');
            self::assertTrue($twoFactor->confirmEnrollment(
                'user-1',
                $totpManager->code($enrollment->secret, $now),
            ));
            $base = new ServerRequest('POST', 'https://example.com/login');
            $request = $base
                ->withAttribute(Session::class, $sessionManager->start($base))
                ->withAttribute(CookieJar::class, new CookieJar());

            self::assertTrue($loginService->attempt(
                $request,
                ['email' => 'alice@example.com', 'password' => 'Secret123'],
            )->isChallengeRequired());
            self::assertNull($loginService->verifyCode($request, 'WRONG-CODE', $auth, $provider));
            self::assertSame(1, $challenges->current($request)?->attempts);
            self::assertSame(4, $twoFactor->remainingRecoveryCodes('user-1'));

            $now += $options->challengeTtl;

            try {
                $loginService->verifyCode(
                    $request,
                    $totpManager->code($enrollment->secret, $now),
                    $auth,
                    $provider,
                );
                self::fail('Expected ChallengeExpiredException');
            } catch (ChallengeExpiredException) {
                $this->addToAssertionCount(1);
            }

            self::assertNull($challenges->current($request));
            self::assertFalse($auth->check($request));

            self::assertTrue($loginService->attempt(
                $request,
                ['email' => 'alice@example.com', 'password' => 'Secret123'],
            )->isChallengeRequired());
            self::assertNotNull($loginService->verifyCode(
                $request,
                $enrollment->recoveryCodes[1],
                $auth,
                $provider,
            ));
            self::assertSame(3, $twoFactor->remainingRecoveryCodes('user-1'));
            self::assertTrue($auth->check($request));
        });
    }
}
