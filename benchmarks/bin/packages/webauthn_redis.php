<?php

declare(strict_types=1);

use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\WebAuthn\ChallengeData;
use Renesans\WebAuthn\Credential;
use Renesans\WebAuthn\Internal\Base64Url;
use Renesans\WebAuthn\RedisChallengeStore;
use Renesans\WebAuthn\RedisCredentialStore;
use Time\Duration;

use function Renesans\Coroutine\async;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 32;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$emitSkipped = static function (string $name, string $reason, string $notes) use ($emit): void {
    $emit([
        'benchmark' => $name,
        'package' => 'webauthn',
        'skipped' => true,
        'reason' => $reason,
        'notes' => $notes,
    ]);
};

$redisHost = getenv('REDIS_HOST') ?: 'redis';
$redisPassword = getenv('REDIS_PASSWORD');

if (!is_string($redisHost) || $redisHost === '') {
    $emitSkipped(
        'redis_webauthn_stores',
        'REDIS_HOST is not configured; Redis WebAuthn stores are network-bound',
        'Run inside benchmarks compose network to measure real Redis round-trips',
    );

    exit(0);
}

if (!is_string($redisPassword) || $redisPassword === '') {
    $emitSkipped(
        'redis_webauthn_stores',
        'REDIS_PASSWORD is not configured; Redis requires AUTH (set it in .env)',
        'Run inside benchmarks compose network with REDIS_PASSWORD from .env to measure real Redis round-trips',
    );

    exit(0);
}

$loop = new EventLoop();
Loop::set($loop);
$redisPrefix = 'renesans:bench:webauthn:' . bin2hex(random_bytes(4)) . ':';
$client = new RedisClient(new RedisOptions(
    host: $redisHost,
    port: (int) (getenv('REDIS_PORT') ?: 6379),
    password: $redisPassword,
    database: (int) (getenv('REDIS_DB') ?: 15),
    clientName: 'renesans-webauthn-bench',
    tls: false,
), null, $loop);

$runCoroutine = static function (callable $callback) use ($loop): mixed {
    $future = async($callback);
    $deadline = hrtime(true) + 60_000_000_000;

    while (!$future->isSettled()) {
        $remaining = $deadline - hrtime(true);

        if ($remaining <= 0) {
            throw new RuntimeException('Redis benchmark setup timed out');
        }

        $loop->runOnce(Duration::fromNanoseconds(max(1, min(10_000_000, $remaining))));
    }

    return $future->await();
};

$runRedisBench = static function (string $name, string $notes, callable $operation) use ($budget, $warmup, $loop, $emit, $emitSkipped): void {
    $future = async(static function () use ($budget, $warmup, $operation): array {
        try {
            for ($i = 0; $i < $warmup; $i++) {
                $operation();
            }

            $ops = 0;
            $elapsedNs = 0;
            $chunk = 8;

            while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
                $start = hrtime(true);

                for ($i = 0; $i < $chunk; $i++) {
                    $operation();
                }

                $elapsedNs += hrtime(true) - $start;
                $ops += $chunk;
                $chunk = min($chunk * 2, 1024);
            }

            return [
                'ok' => true,
                'ops' => $ops,
                'seconds' => $elapsedNs / 1_000_000_000,
                'memory' => memory_get_peak_usage(true),
            ];
        } catch (Throwable $error) {
            return [
                'ok' => false,
                'error' => $error,
            ];
        }
    });

    $deadline = hrtime(true) + 60_000_000_000;

    try {
        while (!$future->isSettled()) {
            $remaining = $deadline - hrtime(true);

            if ($remaining <= 0) {
                throw new RuntimeException('Redis benchmark timed out');
            }

            $loop->runOnce(Duration::fromNanoseconds(max(1, min(10_000_000, $remaining))));
        }

        $result = $future->await();

        if ($result['ok'] !== true) {
            $error = $result['error'];

            throw $error instanceof Throwable ? $error : new RuntimeException('Unknown Redis benchmark error');
        }

        $seconds = (float) $result['seconds'];
        $ops = (int) $result['ops'];
        $emit([
            'benchmark' => $name,
            'package' => 'webauthn',
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
            'rtt_avg_ms' => $ops > 0 ? ($seconds * 1000.0) / $ops : null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => (int) $result['memory'],
            'notes' => $notes,
        ]);
    } catch (Throwable $error) {
        $emitSkipped($name, $error::class . ': ' . $error->getMessage(), $notes);
    }
};

try {
    $now = 1_700_000_000;
    $clock = static fn (): int => $now;

    $challengeData = new ChallengeData(
        challenge: 'ignored',
        type: 'registration',
        rpId: 'example.com',
        userId: 'user-1',
        allowCredentials: null,
        createdAt: 0,
        expiresAt: 0,
        metadata: [
            'userName' => 'alice',
            'displayName' => 'Alice',
            'excludeCredentialIds' => ['cred-a', 'cred-b'],
            'nested' => ['flag' => true, 'values' => [1, 2, 3]],
        ],
    );

    $challengeStore = new RedisChallengeStore($client, $redisPrefix . 'challenge_store:', $clock);
    $storeCounter = 0;

    $runRedisBench(
        'redis_challenge_store',
        'RedisChallengeStore::store SETEX with rotating 128 challenges, codec JSON+base64, real Redis',
        static function () use ($challengeStore, $challengeData, &$storeCounter): void {
            $storeCounter++;
            $challengeStore->store('challenge-' . ($storeCounter & 127), $challengeData, 600);
        },
    );

    $consumeChallenge = Base64Url::encode(str_repeat("\x02", 32));
    $consumeStore = new RedisChallengeStore($client, $redisPrefix . 'challenge_consume:', $clock);

    $runRedisBench(
        'redis_challenge_consume_one_time',
        'RedisChallengeStore store + atomic Lua consume one-time pair, real Redis',
        static function () use ($consumeStore, $challengeData, $consumeChallenge): void {
            $consumeStore->store($consumeChallenge, $challengeData, 60);
            $consumeStore->consume($consumeChallenge);
        },
    );

    $expiredStore = new RedisChallengeStore($client, $redisPrefix . 'challenge_cleanup_expired:', $clock);

    $runRedisBench(
        'redis_challenge_cleanup_expired',
        'RedisChallengeStore::cleanup removes 4 expired challenges per op, real Redis',
        static function () use ($expiredStore, $challengeData, $now): void {
            for ($index = 0; $index < 4; $index++) {
                $expiredStore->store('expired-' . $index, $challengeData, 10);
            }

            $expiredStore->cleanup($now + 100);
        },
    );

    $idleStore = new RedisChallengeStore($client, $redisPrefix . 'challenge_cleanup_idle:', $clock);

    $runCoroutine(static function () use ($idleStore, $challengeData): void {
        for ($index = 0; $index < 8; $index++) {
            $idleStore->store('live-' . $index, $challengeData, 600);
        }
    });

    $runRedisBench(
        'redis_challenge_cleanup_idle',
        'RedisChallengeStore::cleanup scans 8 live challenges without removals, real Redis',
        static function () use ($idleStore, $now): void {
            $idleStore->cleanup($now);
        },
    );

    $credentialId = Base64Url::encode('credential-bench-id');
    $publicKeyCose = Base64Url::encode(str_repeat("\x04", 65));
    $credential = new Credential(
        credentialId: $credentialId,
        userId: 'user-bench-1',
        publicKeyCose: $publicKeyCose,
        userName: 'alice',
        displayName: 'Alice',
        signCount: 7,
        aaguid: '00112233445566778899aabbccddeeff',
        transports: ['internal', 'hybrid'],
        createdAt: 1_699_999_000,
        updatedAt: 1_700_000_000,
        backupEligible: true,
        backupState: false,
    );

    $credentialStore = new RedisCredentialStore($client, $redisPrefix . 'credential:', $clock);

    $runRedisBench(
        'redis_credential_save',
        'RedisCredentialStore::save atomic Lua write + user index consistency, real Redis',
        static function () use ($credentialStore, $credential): void {
            $credentialStore->save($credential);
        },
    );

    $runCoroutine(static function () use ($credentialStore, $credential): void {
        $credentialStore->save($credential);
    });

    $runRedisBench(
        'redis_credential_find_by_credential_id',
        'RedisCredentialStore::findByCredentialId single GET + codec decode, real Redis',
        static function () use ($credentialStore, $credentialId): void {
            $credentialStore->findByCredentialId($credentialId);
        },
    );

    $userCredentials = [];

    for ($index = 0; $index < 8; $index++) {
        $item = new Credential(
            credentialId: Base64Url::encode('user-credential-' . $index),
            userId: 'user-bench-many',
            publicKeyCose: $publicKeyCose,
            userName: 'bob',
            displayName: 'Bob',
            signCount: $index,
            aaguid: '00112233445566778899aabbccddeeff',
            transports: ['internal'],
            createdAt: 1_699_999_000,
            updatedAt: 1_700_000_000,
            backupEligible: false,
            backupState: false,
        );
        $userCredentials[] = $item;
        $runCoroutine(static function () use ($credentialStore, $item): void {
            $credentialStore->save($item);
        });
    }

    $runRedisBench(
        'redis_credential_find_by_user_id',
        'RedisCredentialStore::findByUserId with 8 indexed credentials, real Redis',
        static function () use ($credentialStore): void {
            $credentialStore->findByUserId('user-bench-many');
        },
    );

    $runRedisBench(
        'redis_credential_update_sign_count',
        'RedisCredentialStore::updateSignCount atomic Lua read-modify-write, real Redis',
        static function () use ($credentialStore, $credentialId): void {
            $credentialStore->updateSignCount($credentialId, 42);
        },
    );

    $deleteCredential = new Credential(
        credentialId: Base64Url::encode('credential-delete-id'),
        userId: 'user-bench-delete',
        publicKeyCose: $publicKeyCose,
        userName: 'carol',
        displayName: 'Carol',
        signCount: 1,
        aaguid: '00112233445566778899aabbccddeeff',
        transports: ['internal'],
        createdAt: 1_699_999_000,
        updatedAt: 1_700_000_000,
    );

    $runRedisBench(
        'redis_credential_delete',
        'RedisCredentialStore atomic Lua delete existing credential (save + delete pair), real Redis',
        static function () use ($credentialStore, $deleteCredential): void {
            $credentialStore->save($deleteCredential);
            $credentialStore->delete($deleteCredential->credentialId);
        },
    );
} finally {
    try {
        $future = async(static function () use ($client, $redisPrefix): void {
            $keys = $client->command('KEYS', $redisPrefix . '*');

            if (is_array($keys) && $keys !== []) {
                $client->del(...array_values(array_map(static fn (mixed $key): string => (string) $key, $keys)));
            }
        });

        $deadline = hrtime(true) + 10_000_000_000;

        while (!$future->isSettled()) {
            $remaining = $deadline - hrtime(true);

            if ($remaining <= 0) {
                break;
            }

            $loop->runOnce(Duration::fromNanoseconds(max(1, min(10_000_000, $remaining))));
        }

        if ($future->isSettled()) {
            $future->await();
        }
    } catch (Throwable) {
    }

    try {
        $client->close();
    } catch (Throwable) {
    }

    Loop::reset();
}
