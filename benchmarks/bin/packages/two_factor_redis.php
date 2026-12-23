<?php

declare(strict_types=1);

use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\AuthManager;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\SessionGuard;
use Renesans\Cookie\CookieJar;
use Renesans\Encryption\Encrypter;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Message\ServerRequest;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\Session;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionOptions;
use Renesans\TwoFactor\RedisRecoveryCodeStore;
use Renesans\TwoFactor\RedisTimeStepStore;
use Renesans\TwoFactor\RedisTwoFactorStore;
use Renesans\TwoFactor\RecoveryCodeManager;
use Renesans\TwoFactor\RecoveryCodeOptions;
use Renesans\TwoFactor\Totp;
use Renesans\TwoFactor\TotpManager;
use Renesans\TwoFactor\TwoFactorChallengeManager;
use Renesans\TwoFactor\TwoFactorLoginService;
use Renesans\TwoFactor\TwoFactorManager;
use Renesans\TwoFactor\TwoFactorOptions;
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

$runRedisBench = static function (string $name, string $notes, callable $operation) use (&$loop, $budget, $emit): void {
    $future = async(static function () use ($operation, $budget, &$ops, &$elapsedNs): void {
        for ($i = 0; $i < 20; $i++) {
            $operation();
        }

        $ops = 0;
        $elapsedNs = 0;
        $chunk = 1;
        $budgetNs = (int) ($budget * 1_000_000_000);

        while ($elapsedNs < $budgetNs) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $ops += $chunk;
            $chunk = min($chunk * 2, 32);
        }
    });
    $ops = 0;
    $elapsedNs = 0;
    $deadline = hrtime(true) + (int) (30.0 * 1_000_000_000);

    try {
        while (!$future->isSettled()) {
            $remaining = $deadline - hrtime(true);

            if ($remaining <= 0) {
                throw new RuntimeException('Redis benchmark timed out');
            }

            $loop->runOnce(Duration::fromNanoseconds(max(1, min(10_000_000, $remaining))));
        }

        $future->await();
        $seconds = $elapsedNs / 1_000_000_000;
        $emit([
            'benchmark' => $name,
            'package' => 'two-factor',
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
            'package' => 'two-factor',
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => $notes,
        ]);
    }
};

$redisHost = getenv('REDIS_HOST') ?: 'redis';
$redisPassword = getenv('REDIS_PASSWORD');

if (!is_string($redisHost) || $redisHost === '') {
    $emit([
        'benchmark' => 'redis_two_factor_store_secret',
        'package' => 'two-factor',
        'skipped' => true,
        'reason' => 'REDIS_HOST is not configured; Redis stores are network-bound',
        'notes' => 'Run inside benchmarks compose network to measure real Redis round-trips',
    ]);
    exit(0);
}

if (!is_string($redisPassword) || $redisPassword === '') {
    $emit([
        'benchmark' => 'redis_two_factor_store_secret',
        'package' => 'two-factor',
        'skipped' => true,
        'reason' => 'REDIS_PASSWORD is not configured; Redis requires AUTH (set it in .env)',
        'notes' => 'Run inside benchmarks compose network with REDIS_PASSWORD from .env to measure real Redis round-trips',
    ]);
    exit(0);
}

$loop = new EventLoop();
Loop::set($loop);
$runCoroutine = static function (callable $callback) use ($loop): void {
    $future = async($callback);
    $deadline = hrtime(true) + (int) (10.0 * 1_000_000_000);

    while (!$future->isSettled()) {
        $remaining = $deadline - hrtime(true);

        if ($remaining <= 0) {
            throw new RuntimeException('Redis coroutine timed out');
        }

        $loop->runOnce(Duration::fromNanoseconds(max(1, min(10_000_000, $remaining))));
    }

    $future->await();
};
$prefix = 'renesans:bench:two_factor_redis:' . bin2hex(random_bytes(6)) . ':';
$client = new RedisClient(new RedisOptions(
    host: $redisHost,
    port: (int) (getenv('REDIS_PORT') ?: 6379),
    password: $redisPassword,
    database: (int) (getenv('REDIS_DB') ?: 15),
    clientName: 'renesans-two-factor-redis-bench',
    tls: false,
), null, $loop);

$encrypter = Encrypter::fromSecret('renesans-bench-two-factor-secret-0123456789abcdef', 'bench-key');
$encryptSecret = static fn (string $plaintext, string $aad): string => $encrypter->encrypt($plaintext, $aad);
$decryptSecret = static fn (string $payload, string $aad): string => $encrypter->decrypt($payload, $aad);

try {
    $hasher = new PasswordHasher(new PasswordHasherOptions(
        memoryCost: 1024,
        timeCost: 1,
        threads: 1,
        bcryptCost: 4,
    ));
    $fixedNow = 1_700_000_000;
    $clock = static function () use (&$fixedNow): int {
        return $fixedNow;
    };
    $secret = '12345678901234567890';
    $recoveryManager = new RecoveryCodeManager($hasher, new RecoveryCodeOptions(count: 4, length: 10, segments: 2));
    $recoveryResult = $recoveryManager->generate(4);
    $recoveryHashes = $recoveryResult->hashedCodes;
    $recoveryCode = $recoveryResult->plainCodes[0];
    $recoveryPayload = json_encode($recoveryHashes, JSON_THROW_ON_ERROR);

    $factorStore = new RedisTwoFactorStore($client, $prefix . 'factor:', $clock, $encryptSecret, $decryptSecret);

    $runRedisBench('redis_two_factor_store_secret', 'RedisTwoFactorStore::storeSecret HSET + HSETNX created_at', static function () use ($factorStore, $secret): void {
        $factorStore->storeSecret('user-1', $secret);
    });

    $runCoroutine(static function () use ($factorStore, $secret): void {
        $factorStore->storeSecret('user-1', $secret);
    });
    $runRedisBench('redis_two_factor_get_secret', 'RedisTwoFactorStore::getSecret HGET + base64 decode', static function () use ($factorStore): void {
        $factorStore->getSecret('user-1');
    });

    $runRedisBench('redis_two_factor_enable', 'RedisTwoFactorStore::enable atomic Lua check + HSET', static function () use ($factorStore): void {
        $factorStore->enable('user-1');
    });

    $runRedisBench('redis_two_factor_pending', 'RedisTwoFactorStore pending secret + recovery codes store/read cycle', static function () use ($factorStore, $secret, $recoveryPayload): void {
        $factorStore->storePendingSecret('user-1', $secret);
        $factorStore->getPendingSecret('user-1');
        $factorStore->storePendingRecoveryCodes('user-1', ['h1', 'h2']);
        $factorStore->getPendingRecoveryCodes('user-1');
    });

    $recoveryStore = new RedisRecoveryCodeStore($client, $recoveryManager, $prefix . 'recovery:');

    $runRedisBench('redis_recovery_store', 'RedisRecoveryCodeStore::store JSON payload SET', static function () use ($recoveryStore, $recoveryHashes): void {
        $recoveryStore->store('user-1', $recoveryHashes);
    });

    $runRedisBench('redis_recovery_consume', 'RedisRecoveryCodeStore::consume GET + verify + CAS Lua, store reset included', static function () use ($client, $recoveryStore, $recoveryPayload, $recoveryCode, $prefix): void {
        $client->set($prefix . 'recovery:user-1', $recoveryPayload);
        $recoveryStore->consume('user-1', $recoveryCode);
    });

    $runCoroutine(static function () use ($recoveryStore, $recoveryHashes): void {
        $recoveryStore->store('user-1', $recoveryHashes);
    });
    $runRedisBench('redis_recovery_count', 'RedisRecoveryCodeStore::count GET + decode + validation', static function () use ($recoveryStore): void {
        $recoveryStore->count('user-1');
    });

    $runRedisBench('redis_recovery_regenerate', 'RedisRecoveryCodeStore::regenerate 4 low-cost Argon2id hashes + SET', static function () use ($recoveryStore): void {
        $recoveryStore->regenerate('user-1', 4);
    });

    $runRedisBench('redis_recovery_clear', 'RedisRecoveryCodeStore::clear DEL', static function () use ($recoveryStore): void {
        $recoveryStore->clear('user-1');
    });

    $stepNow = 1_700_000_000;
    $stepClock = static function () use (&$stepNow): int {
        return $stepNow;
    };
    $timeStepStore = new RedisTimeStepStore($client, $prefix . 'time_step:', $stepClock);
    $reserveIndex = 0;

    $runRedisBench('redis_time_step_reserve', 'RedisTimeStepStore::reserve atomic Lua with expiry index', static function () use ($timeStepStore, &$reserveIndex): void {
        $reserveIndex++;
        $timeStepStore->reserve('user-' . ($reserveIndex % 32), intdiv($reserveIndex, 32) + 1, 1_700_100_000);
    });

    $runCoroutine(static function () use ($timeStepStore): void {
        $timeStepStore->reserve('user-last', 7, 1_700_100_000);
    });
    $runRedisBench('redis_time_step_last_used', 'RedisTimeStepStore::lastUsed GET + numeric validation', static function () use ($timeStepStore): void {
        $timeStepStore->lastUsed('user-last');
    });

    $cleanupNow = 1_700_000_000;
    $cleanupClock = static function () use (&$cleanupNow): int {
        return $cleanupNow;
    };
    $cleanupStore = new RedisTimeStepStore($client, $prefix . 'time_step_cleanup:', $cleanupClock);
    $cleanupIndex = 0;

    $runRedisBench('redis_time_step_reserve_cleanup', 'RedisTimeStepStore reserve then cleanup one expired reservation', static function () use ($cleanupStore, &$cleanupNow, &$cleanupIndex): void {
        $cleanupIndex++;
        $cleanupStore->reserve('user-' . ($cleanupIndex % 32), $cleanupIndex, $cleanupNow + 1);
        $cleanupNow += 2;
        $cleanupStore->cleanup($cleanupNow);
    });

    $flowNow = 1_700_000_000;
    $flowClock = static function () use (&$flowNow): int {
        return $flowNow;
    };
    $flowOptions = new TwoFactorOptions(clock: $flowClock, recoveryCount: 4, recoveryLength: 10, recoverySegments: 2);
    $flowFactorStore = new RedisTwoFactorStore($client, $prefix . 'flow_factor:', $flowClock, $encryptSecret, $decryptSecret);
    $flowRecoveryStore = new RedisRecoveryCodeStore($client, $recoveryManager, $prefix . 'flow_recovery:');
    $runCoroutine(static function () use ($flowFactorStore, $flowRecoveryStore, $secret, $recoveryHashes): void {
        $flowFactorStore->storeSecret('user-1', $secret);
        $flowFactorStore->enable('user-1');
        $flowRecoveryStore->store('user-1', $recoveryHashes);
    });
    $flowTimeStepStore = new RedisTimeStepStore($client, $prefix . 'flow_time_step:', $flowClock);
    $flowTotpManager = new TotpManager(new Totp(clock: $flowClock), $flowTimeStepStore, $flowClock);
    $flowTwoFactor = new TwoFactorManager(
        $flowOptions,
        $flowFactorStore,
        $flowRecoveryStore,
        $flowTotpManager,
        $recoveryManager,
    );
    $flowChallenges = new TwoFactorChallengeManager($flowOptions);
    $flowProvider = new InMemoryUserProvider();
    $flowUser = new GenericUser('user-1', $hasher->hash('Secret123'), ['user'], [], ['email' => 'alice@example.com']);
    $flowProvider->add($flowUser, ['email' => 'alice@example.com']);
    $flowAuthenticator = new PasswordAuthenticator($flowProvider, $hasher);
    $flowAuth = new AuthManager(
        new SessionGuard($flowProvider),
        $flowAuthenticator,
    );
    $flowSessionManager = new SessionManager(
        new InMemorySessionStore($flowClock),
        new SessionOptions(secure: false, gcProbability: 0),
        $flowClock,
    );
    $flowLogin = new TwoFactorLoginService($flowTwoFactor, $flowChallenges, $flowAuthenticator, $flowAuth);
    $flowBaseRequest = new ServerRequest('POST', 'https://example.com/login');
    $makeFlowRequest = static function () use ($flowBaseRequest, $flowSessionManager): ServerRequestInterface {
        return $flowBaseRequest
            ->withAttribute(Session::class, $flowSessionManager->start($flowBaseRequest))
            ->withAttribute(CookieJar::class, new CookieJar());
    };

    $runRedisBench('redis_flow_attempt', 'TwoFactorLoginService::attempt with Redis factor status and in-memory session/auth', static function () use ($flowLogin, $makeFlowRequest): void {
        $flowLogin->attempt(
            $makeFlowRequest(),
            ['email' => 'alice@example.com', 'password' => 'Secret123'],
            true,
        );
    });

    $runRedisBench('redis_flow_start_verify_code', 'TwoFactorLoginService::start + verifyCode TOTP with Redis stores', static function () use ($flowLogin, $flowTotpManager, $flowUser, $flowAuth, $flowProvider, $secret, &$flowNow, $makeFlowRequest): void {
        $flowNow += 30;
        $request = $makeFlowRequest();
        $flowLogin->start($request, $flowUser, true);
        $flowLogin->verifyCode($request, $flowTotpManager->code($secret, $flowNow), $flowAuth, $flowProvider);
    });
} catch (Throwable $error) {
    $emit([
        'benchmark' => 'redis_two_factor_redis_setup',
        'package' => 'two-factor',
        'skipped' => true,
        'reason' => $error::class . ': ' . $error->getMessage(),
        'notes' => 'Redis two-factor benchmark setup',
    ]);
} finally {
    try {
        $cleanup = async(static function () use ($client, $prefix): void {
            $keys = $client->command('KEYS', $prefix . '*');

            if (is_array($keys) && $keys !== []) {
                $normalized = [];

                foreach ($keys as $key) {
                    if (is_string($key) && $key !== '') {
                        $normalized[] = $key;
                    }
                }

                if ($normalized !== []) {
                    $client->del(...$normalized);
                }
            }
        });
        $deadline = hrtime(true) + (int) (5.0 * 1_000_000_000);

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
