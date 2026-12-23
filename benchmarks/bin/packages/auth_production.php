<?php

declare(strict_types=1);

use Renesans\Auth\ApiToken;
use Renesans\Auth\ApiTokenGuard;
use Renesans\Auth\ApiTokenManager;
use Renesans\Auth\ApiTokenOptions;
use Renesans\Auth\AuthManager;
use Renesans\Auth\EmailVerificationManager;
use Renesans\Auth\EmailVerificationOptions;
use Renesans\Auth\EmailVerificationToken;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryApiTokenStore;
use Renesans\Auth\InMemoryRememberTokenStore;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\PasskeyLoginService;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\PasswordResetManager;
use Renesans\Auth\PasswordResetOptions;
use Renesans\Auth\PasswordResetToken;
use Renesans\Auth\RedisApiTokenStore;
use Renesans\Auth\RedisEmailVerificationStore;
use Renesans\Auth\RedisPasswordResetStore;
use Renesans\Auth\RedisRememberTokenStore;
use Renesans\Auth\RememberMeManager;
use Renesans\Auth\RememberMeOptions;
use Renesans\Auth\RememberToken;
use Renesans\Auth\SessionGuard;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Uri;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\Password\PasswordPolicy;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Session\Session;
use Renesans\WebAuthn\AuthenticationResponse;
use Renesans\WebAuthn\InMemoryChallengeStore;
use Renesans\WebAuthn\InMemoryCredentialStore;
use Renesans\WebAuthn\PasskeyManager;
use Renesans\WebAuthn\RegistrationResponse;
use Renesans\WebAuthn\Tests\Support\Authenticator;
use Renesans\WebAuthn\WebAuthnOptions;
use Time\Duration;

use function Renesans\Coroutine\async;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$runBench = static function (string $name, string $package, string $notes, callable $operation) use ($budget, $warmup, $emit): void {
    try {
        for ($i = 0; $i < $warmup; $i++) {
            $operation();
        }

        $ops = 0;
        $elapsedNs = 0;
        $chunk = 32;

        while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $ops += $chunk;
            $chunk = min($chunk * 2, 8192);
        }

        $seconds = $elapsedNs / 1_000_000_000;
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
            'rtt_avg_ms' => null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ]);
    } catch (Throwable $error) {
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => $notes,
        ]);
    }
};

$loop = new EventLoop();

$runRedisBench = static function (string $name, string $notes, callable $operation) use ($budget, $warmup, $emit, $loop): void {
    try {
        $future = async(static function () use ($operation, $budget, $warmup): array {
            for ($i = 0; $i < $warmup; $i++) {
                $operation();
            }

            $ops = 0;
            $elapsedNs = 0;
            $chunk = 16;

            while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
                $start = hrtime(true);

                for ($i = 0; $i < $chunk; $i++) {
                    $operation();
                }

                $elapsedNs += hrtime(true) - $start;
                $ops += $chunk;
                $chunk = min($chunk * 2, 1024);
            }

            return [$ops, $elapsedNs / 1_000_000_000];
        });

        $deadline = hrtime(true) + (int) (30.0 * 1_000_000_000);

        while (!$future->isSettled()) {
            $remaining = $deadline - hrtime(true);

            if ($remaining <= 0) {
                throw new RuntimeException('Redis benchmark timed out');
            }

            $loop->runOnce(Duration::fromNanoseconds(max(1, min(10_000_000, $remaining))));
        }

        [$ops, $seconds] = $future->await();

        $emit([
            'benchmark' => $name,
            'package' => 'auth',
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
            'rtt_avg_ms' => null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ]);
    } catch (Throwable $error) {
        $emit([
            'benchmark' => $name,
            'package' => 'auth',
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => $notes,
        ]);
    }
};

$now = 1_700_000_000;
$clock = static fn (): int => $now;
$hasher = new PasswordHasher(new PasswordHasherOptions(
    memoryCost: 1024,
    timeCost: 1,
    threads: 1,
    bcryptCost: 4,
));
$provider = new InMemoryUserProvider();
$provider->add(
    new GenericUser('u-1', null, ['user'], ['posts.read', 'posts.update'], ['name' => 'Alice', 'email' => 'alice@example.com']),
    ['email' => 'alice@example.com'],
);

$apiInMemoryStore = new InMemoryApiTokenStore();
$apiManager = new ApiTokenManager($apiInMemoryStore, new ApiTokenOptions(defaultTtl: 3600), $clock);
$apiIssueCounter = 0;

$runBench('api_token_manager_issue', 'auth', 'ApiTokenManager::issue with in-memory store', static function () use (&$apiInMemoryStore, &$apiManager, $clock, &$apiIssueCounter): void {
    if ((++$apiIssueCounter & 511) === 0) {
        $apiInMemoryStore = new InMemoryApiTokenStore();
        $apiManager = new ApiTokenManager($apiInMemoryStore, new ApiTokenOptions(defaultTtl: 3600), $clock);
    }

    $apiManager->issue('u-1', 'Bench', ['posts.read']);
});

$apiInMemoryStore = new InMemoryApiTokenStore();
$apiManager = new ApiTokenManager($apiInMemoryStore, new ApiTokenOptions(defaultTtl: 3600), $clock);
$apiIssued = $apiManager->issue('u-1', 'Bench', ['posts.read']);
$apiFindCounter = 0;

$runBench('api_token_manager_find', 'auth', 'ApiTokenManager::find parse + store lookup + hash verification', static function () use (&$apiInMemoryStore, &$apiManager, &$apiIssued, $clock, &$apiFindCounter): void {
    if ((++$apiFindCounter & 511) === 0) {
        $apiInMemoryStore = new InMemoryApiTokenStore();
        $apiManager = new ApiTokenManager($apiInMemoryStore, new ApiTokenOptions(defaultTtl: 3600), $clock);
        $apiIssued = $apiManager->issue('u-1', 'Bench', ['posts.read']);
    }

    $apiManager->find($apiIssued->plainToken);
});

$apiVerifyCounter = 0;

$runBench('api_token_manager_verify', 'auth', 'ApiTokenManager::verify parse + store lookup + hash verification', static function () use (&$apiInMemoryStore, &$apiManager, &$apiIssued, $clock, &$apiVerifyCounter): void {
    if ((++$apiVerifyCounter & 511) === 0) {
        $apiInMemoryStore = new InMemoryApiTokenStore();
        $apiManager = new ApiTokenManager($apiInMemoryStore, new ApiTokenOptions(defaultTtl: 3600), $clock);
        $apiIssued = $apiManager->issue('u-1', 'Bench', ['posts.read']);
    }

    $apiManager->verify($apiIssued->plainToken);
});

$apiInMemoryStore = new InMemoryApiTokenStore();
$apiManager = new ApiTokenManager($apiInMemoryStore, new ApiTokenOptions(defaultTtl: 3600), $clock);
$apiRotateCurrent = $apiManager->issue('u-1', 'Bench', ['posts.read'])->token;
$apiRotateCounter = 0;

$runBench('api_token_manager_rotate', 'auth', 'ApiTokenManager::rotate issue new + revoke old with in-memory store', static function () use (&$apiInMemoryStore, &$apiManager, &$apiRotateCurrent, $clock, &$apiRotateCounter): void {
    if ((++$apiRotateCounter & 255) === 0) {
        $apiInMemoryStore = new InMemoryApiTokenStore();
        $apiManager = new ApiTokenManager($apiInMemoryStore, new ApiTokenOptions(defaultTtl: 3600), $clock);
        $apiRotateCurrent = $apiManager->issue('u-1', 'Bench', ['posts.read'])->token;
    }

    $apiRotateCurrent = $apiManager->rotate($apiRotateCurrent)->token;
});

$guardStore = new InMemoryApiTokenStore();
$guardManager = new ApiTokenManager($guardStore, new ApiTokenOptions(defaultTtl: 3600), $clock);
$guard = new ApiTokenGuard($guardManager, $provider);
$guardIssued = $guardManager->issue('u-1', 'Guard', ['posts.read']);
$bearerRequest = (new ServerRequest('GET', new Uri('/')))->withHeader('Authorization', 'Bearer ' . $guardIssued->plainToken);
$apiKeyRequest = (new ServerRequest('GET', new Uri('/')))->withHeader('X-API-Key', $guardIssued->plainToken);

$runBench('api_token_guard_authenticate_bearer', 'auth', 'ApiTokenGuard::authenticateResult Bearer header + find + touch', static function () use ($guard, $bearerRequest): void {
    $guard->authenticateResult($bearerRequest);
});

$runBench('api_token_guard_authenticate_api_key', 'auth', 'ApiTokenGuard::authenticateResult X-API-Key header + find + touch', static function () use ($guard, $apiKeyRequest): void {
    $guard->authenticateResult($apiKeyRequest);
});

$authManager = new AuthManager(
    new SessionGuard($provider),
    new PasswordAuthenticator($provider, $hasher),
    null,
    null,
    null,
    $guard,
);

$runBench('auth_manager_authenticate_api_token', 'auth', 'AuthManager::authenticate API token via X-API-Key fallback', static function () use ($authManager, $apiKeyRequest): void {
    $authManager->authenticate($apiKeyRequest);
});

$passkeyOptions = new WebAuthnOptions(
    rpId: 'example.com',
    rpName: 'Example RP',
    allowedOrigins: ['https://example.com'],
    timeout: 60000,
    clock: $clock,
);
$passkeyCredentialStore = new InMemoryCredentialStore($clock);
$passkeyChallengeStore = new InMemoryChallengeStore($clock);
$passkeyWebauthn = new PasskeyManager($passkeyOptions, $passkeyCredentialStore, $passkeyChallengeStore);
$passkeyAuthManager = new AuthManager(
    new SessionGuard($provider),
    new PasswordAuthenticator($provider, $hasher),
    null,
    new RememberMeManager(new InMemoryRememberTokenStore(), $provider, new RememberMeOptions(lifetime: 3600, secure: false), $clock),
    null,
);
$passkeyService = new PasskeyLoginService($passkeyWebauthn, $provider, $passkeyAuthManager, $clock);
$passkey = Authenticator::key(-7);
$registrationOptions = $passkeyService->beginRegistration('u-1', 'alice', 'Alice');
$registrationClientData = Authenticator::clientData('webauthn.create', $registrationOptions->challenge);
$registrationAuthData = Authenticator::authDataRegistration($passkey, 'example.com', 'cred-bench', 0x5d, 5);
$passkeyService->finishRegistration(RegistrationResponse::fromArray(Authenticator::registrationResponse(
    'cred-bench',
    $registrationClientData,
    Authenticator::noneAttestation($registrationAuthData),
)));

$passkeyBeginCounter = 0;

$runBench('passkey_login_begin_authentication', 'auth', 'PasskeyLoginService::beginAuthentication user lookup + challenge store', static function () use (&$passkeyChallengeStore, &$passkeyWebauthn, &$passkeyService, $passkeyOptions, $passkeyCredentialStore, $provider, $passkeyAuthManager, $clock, &$passkeyBeginCounter): void {
    if ((++$passkeyBeginCounter & 511) === 0) {
        $passkeyChallengeStore = new InMemoryChallengeStore($clock);
        $passkeyWebauthn = new PasskeyManager($passkeyOptions, $passkeyCredentialStore, $passkeyChallengeStore);
        $passkeyService = new PasskeyLoginService($passkeyWebauthn, $provider, $passkeyAuthManager, $clock);
    }

    $passkeyService->beginAuthentication('u-1');
});

$passkeySignCount = 6;
$passkeyFinishCounter = 0;

$runBench('passkey_login_finish_authentication', 'auth', 'PasskeyLoginService::finishAuthentication WebAuthn verify + AuthManager session login', static function () use (&$passkeyChallengeStore, &$passkeyWebauthn, &$passkeyService, $passkeyOptions, $passkeyCredentialStore, $provider, $passkeyAuthManager, $clock, $passkey, &$passkeySignCount, &$passkeyFinishCounter): void {
    if ((++$passkeyFinishCounter & 511) === 0) {
        $passkeyChallengeStore = new InMemoryChallengeStore($clock);
        $passkeyWebauthn = new PasskeyManager($passkeyOptions, $passkeyCredentialStore, $passkeyChallengeStore);
        $passkeyService = new PasskeyLoginService($passkeyWebauthn, $provider, $passkeyAuthManager, $clock);
    }

    $options = $passkeyService->beginAuthentication('u-1');
    $clientData = Authenticator::clientData('webauthn.get', $options->challenge);
    $authData = Authenticator::authDataAuthentication('example.com', 0x1d, ++$passkeySignCount);
    $response = AuthenticationResponse::fromArray(
        Authenticator::authenticationResponse('cred-bench', $clientData, $authData, $passkey, 'u-1'),
    );
    $request = (new ServerRequest('POST', new Uri('https://example.com/passkey/login')))
        ->withAttribute(Session::class, new Session('bench-session'));

    $passkeyService->finishAuthentication($request, $response);
});

$resetPolicy = new PasswordPolicy(minLength: 8);
$resetProvider = new InMemoryUserProvider();
$resetProvider->add(new GenericUser('u-1', null, ['user'], []), ['email' => 'alice@example.com']);

$redisHost = getenv('REDIS_HOST') ?: 'redis';
$redisPassword = getenv('REDIS_PASSWORD');
$redisSkipReason = !is_string($redisHost) || $redisHost === ''
    ? 'REDIS_HOST is not configured; Redis auth stores are network-bound'
    : (!is_string($redisPassword) || $redisPassword === ''
        ? 'REDIS_PASSWORD is not configured; Redis requires AUTH (set it in .env)'
        : null);

if ($redisSkipReason !== null) {
    foreach ([
        'redis_remember_save',
        'redis_remember_find',
        'redis_remember_delete_for_user',
        'redis_api_token_save',
        'redis_api_token_find',
        'redis_api_token_touch',
        'redis_api_token_revoke',
        'redis_api_token_list_for_user',
        'redis_password_reset_save',
        'redis_password_reset_consume',
        'password_reset_manager_request',
        'password_reset_manager_reset',
        'redis_email_verification_save',
        'redis_email_verification_consume',
        'email_verification_manager_request',
        'email_verification_manager_verify',
    ] as $name) {
        $emit([
            'benchmark' => $name,
            'package' => 'auth',
            'skipped' => true,
            'reason' => $redisSkipReason,
            'notes' => 'Run inside benchmarks compose network to measure real Redis round-trips',
        ]);
    }
} else {
    Loop::set($loop);
    $redisPrefix = 'renesans:bench:auth_production:' . bin2hex(random_bytes(4)) . ':';
    $client = new RedisClient(new RedisOptions(
        host: $redisHost,
        port: (int) (getenv('REDIS_PORT') ?: 6379),
        password: (string) $redisPassword,
        database: (int) (getenv('REDIS_DB') ?: 15),
        clientName: 'renesans-auth-production-bench',
        tls: false,
    ), null, $loop);

    try {
        $rememberPrefix = $redisPrefix . 'remember:';
        $rememberStore = new RedisRememberTokenStore($client, $rememberPrefix, $clock);
        $rememberToken = new RememberToken('bench-selector', 'bench-user', hash('sha256', 'bench-validator'), $now + 3600);

        $runRedisBench('redis_remember_save', 'RedisRememberTokenStore::save with TTL and user index', static function () use ($rememberStore, $rememberToken): void {
            $rememberStore->save($rememberToken);
        });

        $runRedisBench('redis_remember_find', 'RedisRememberTokenStore::find active token GET + decode', static function () use ($rememberStore): void {
            $rememberStore->find('bench-selector');
        });

        $runRedisBench('redis_remember_delete_for_user', 'RedisRememberTokenStore::deleteForUser user index cleanup', static function () use ($rememberStore): void {
            $rememberStore->deleteForUser('bench-user');
        });

        $apiPrefix = $redisPrefix . 'api-token:';
        $apiStore = new RedisApiTokenStore($client, $apiPrefix, $clock);
        $apiToken = new ApiToken(
            id: 'bench-api-selector',
            name: 'Bench',
            userId: 'bench-user',
            permissions: ['posts.read'],
            expiresAt: $now + 3600,
            createdAt: $now,
            tokenHash: hash('sha256', 'bench-api-plain'),
            fingerprint: 'rnsp_bench...',
        );

        $runRedisBench('redis_api_token_save', 'RedisApiTokenStore::save with TTL and user set index', static function () use ($apiStore, $apiToken): void {
            $apiStore->save($apiToken);
        });

        $runRedisBench('redis_api_token_find', 'RedisApiTokenStore::findBySelector GET + JSON decode', static function () use ($apiStore): void {
            $apiStore->findBySelector('bench-api-selector');
        });

        $runRedisBench('redis_api_token_touch', 'RedisApiTokenStore::touchLastUsed read-modify-write', static function () use ($apiStore, $now): void {
            $apiStore->touchLastUsed('bench-api-selector', $now + 1);
        });

        $runRedisBench('redis_api_token_revoke', 'RedisApiTokenStore save + revoke reset per operation', static function () use ($apiStore, $apiToken, $now): void {
            $apiStore->save($apiToken);
            $apiStore->revoke('bench-api-selector', $now + 5);
        });

        $runRedisBench('redis_api_token_list_for_user', 'RedisApiTokenStore::listForUser user index + token fetch', static function () use ($apiStore): void {
            $apiStore->listForUser('bench-user');
        });

        $resetPrefix = $redisPrefix . 'password-reset:';
        $resetStore = new RedisPasswordResetStore($client, $resetPrefix, $clock);
        $resetManager = new PasswordResetManager(
            $resetStore,
            $resetProvider,
            $hasher,
            $resetPolicy,
            new PasswordResetOptions(ttl: 600, tokenBytes: 32),
            $clock,
        );
        $resetToken = new PasswordResetToken('bench-user', hash('sha256', 'bench-reset-plain'), $now + 600, $now);

        $runRedisBench('redis_password_reset_save', 'RedisPasswordResetStore::save invalidates previous user token', static function () use ($resetStore, $resetToken): void {
            $resetStore->save($resetToken);
        });

        $runRedisBench('redis_password_reset_consume', 'RedisPasswordResetStore save + atomic consume reset per operation', static function () use ($resetStore, $resetToken, $now): void {
            $resetStore->save($resetToken);
            $resetStore->consume($resetToken->tokenHash, $now);
        });

        $runRedisBench('password_reset_manager_request', 'PasswordResetManager::request provider lookup + Redis token save', static function () use ($resetManager): void {
            $resetManager->request('u-1');
        });

        $runRedisBench('password_reset_manager_reset', 'PasswordResetManager request + resetPassword lookup, policy, consume, low-cost hash', static function () use ($resetManager): void {
            $result = $resetManager->request('u-1');
            $resetManager->resetPassword($result->plainToken, 'NewPass123');
        });

        $verificationPrefix = $redisPrefix . 'email-verification:';
        $verificationStore = new RedisEmailVerificationStore($client, $verificationPrefix, $clock);
        $verificationManager = new EmailVerificationManager(
            $verificationStore,
            $resetProvider,
            new EmailVerificationOptions(ttl: 600, tokenBytes: 32),
            $clock,
        );
        $verificationToken = new EmailVerificationToken('bench-user', hash('sha256', 'bench-verify-plain'), $now + 600, $now);

        $runRedisBench('redis_email_verification_save', 'RedisEmailVerificationStore::save invalidates previous user token', static function () use ($verificationStore, $verificationToken): void {
            $verificationStore->save($verificationToken);
        });

        $runRedisBench('redis_email_verification_consume', 'RedisEmailVerificationStore save + atomic consume reset per operation', static function () use ($verificationStore, $verificationToken, $now): void {
            $verificationStore->save($verificationToken);
            $verificationStore->consume($verificationToken->tokenHash, $now);
        });

        $runRedisBench('email_verification_manager_request', 'EmailVerificationManager::request provider lookup + Redis token save', static function () use ($verificationManager): void {
            $verificationManager->request('u-1');
        });

        $runRedisBench('email_verification_manager_verify', 'EmailVerificationManager request + verify consume, provider lookup', static function () use ($verificationManager): void {
            $result = $verificationManager->request('u-1');
            $verificationManager->verify($result->plainToken);
        });
    } catch (Throwable $error) {
        $emit([
            'benchmark' => 'redis_auth_production_setup',
            'package' => 'auth',
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => 'Redis auth production benchmark failed during setup',
        ]);
    } finally {
        try {
            $cleanup = async(static function () use ($client, $redisPrefix): void {
                $keys = $client->command('KEYS', $redisPrefix . '*');

                if (is_array($keys) && $keys !== []) {
                    foreach (array_chunk(array_values(array_map(static fn (mixed $key): string => (string) $key, $keys)), 500) as $chunk) {
                        $client->del(...$chunk);
                    }
                }
            });
            $deadline = hrtime(true) + (int) (10.0 * 1_000_000_000);

            while (!$cleanup->isSettled()) {
                $remaining = $deadline - hrtime(true);

                if ($remaining <= 0) {
                    break;
                }

                $loop->runOnce(Duration::fromNanoseconds(max(1, min(10_000_000, $remaining))));
            }

            if ($cleanup->isSettled()) {
                $cleanup->await();
            }
        } catch (Throwable) {
        }

        try {
            $client->close();
        } catch (Throwable) {
        }

        Loop::reset();
    }
}
