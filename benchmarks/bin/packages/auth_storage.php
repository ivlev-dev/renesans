<?php

declare(strict_types=1);

use Renesans\Auth\ApiToken;
use Renesans\Auth\EmailVerificationToken;
use Renesans\Auth\PasswordResetToken;
use Renesans\Auth\RememberToken;
use Renesans\AuthStorage\AuthSchema;
use Renesans\AuthStorage\DatabaseAccessTokenStore;
use Renesans\AuthStorage\DatabaseApiTokenStore;
use Renesans\AuthStorage\DatabaseAuthorizationCodeStore;
use Renesans\AuthStorage\DatabaseChallengeStore;
use Renesans\AuthStorage\DatabaseClientStore;
use Renesans\AuthStorage\DatabaseCredentialStore;
use Renesans\AuthStorage\DatabaseEmailVerificationStore;
use Renesans\AuthStorage\DatabasePasswordResetStore;
use Renesans\AuthStorage\DatabaseRecoveryCodeStore;
use Renesans\AuthStorage\DatabaseRefreshTokenStore;
use Renesans\AuthStorage\DatabaseRememberTokenStore;
use Renesans\AuthStorage\DatabaseTimeStepStore;
use Renesans\AuthStorage\DatabaseTwoFactorStore;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\Mysql\MysqlDriver;
use Renesans\Database\Postgres\PostgresDriver;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\Encryption\Encrypter;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\OAuth2\Server\Model\AccessToken;
use Renesans\OAuth2\Server\Model\AuthorizationCode;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Model\RefreshToken;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\Password\PasswordAlgorithm;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\TwoFactor\RecoveryCodeManager;
use Renesans\TwoFactor\RecoveryCodeOptions;
use Renesans\WebAuthn\ChallengeData;
use Renesans\WebAuthn\Credential;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

function benchmarkRequiredEnv(string $name): string
{
    $value = getenv($name);

    if (!is_string($value) || $value === '') {
        throw new RuntimeException($name . ' is not configured; set it in .env (openssl rand -hex 32)');
    }

    return $value;
}

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$runInCoroutine = static function (callable $callback): mixed {
    $loop = new EventLoop();
    Loop::set($loop);

    try {
        return CoroutineRunner::run($callback, $loop);
    } finally {
        Loop::reset();
    }
};

$scenarioNames = [
    'oauth2_client_save_find',
    'oauth2_code_save_consume',
    'access_token_save_find_revoke_family',
    'refresh_token_save_find_rotate_revoke_family',
    'webauthn_credential_save_find_update',
    'webauthn_challenge_store_consume',
    'two_factor_store_secret',
    'two_factor_recovery_store_consume',
    'two_factor_timestep_reserve',
    'remember_token_save_find',
    'api_token_save_find_touch_list_revoke',
    'password_reset_save_consume',
    'email_verification_save_consume',
];

$runBench = static function (
    string $name,
    string $package,
    string $notes,
    int $warmup,
    callable $operation,
) use ($budget, $emit): void {
    try {
        for ($i = 0; $i < $warmup; $i++) {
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

            $chunkNs = hrtime(true) - $start;
            $elapsedNs += $chunkNs;
            $ops += $chunk;
            $perOpNs = max(1, intdiv($chunkNs, $chunk));
            $chunk = max(1, min(4096, intdiv(4_000_000, $perOpNs)));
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

$runInCoroutine(function () use ($quick, $runBench, $emit, $scenarioNames): void {
    $clock = 1_700_000_000;
    $clockFn = static fn (): int => $clock;

    $driverConfigs = [
        'sqlite' => [
            'driver' => new SqliteDriver(),
            'options' => null,
            'warmup' => $quick ? 20 : 50,
        ],
        'pgsql' => [
            'driver' => new PostgresDriver(),
            'options' => static fn (): ConnectionOptions => new ConnectionOptions(
                'pgsql',
                getenv('POSTGRES_HOST') ?: 'postgres',
                (int) (getenv('POSTGRES_PORT') ?: '5432'),
                getenv('POSTGRES_DB') ?: 'renesans',
                getenv('POSTGRES_USER') ?: 'renesans',
                benchmarkRequiredEnv('POSTGRES_PASSWORD'),
                [
                    'connect_timeout' => 2.0,
                    'request_timeout' => 5.0,
                    'application_name' => 'renesans-auth-storage-bench',
                    'sslmode' => 'disable',
                ],
            ),
            'warmup' => $quick ? 3 : 5,
        ],
        'mysql' => [
            'driver' => new MysqlDriver(),
            'options' => static fn (): ConnectionOptions => new ConnectionOptions(
                'mysql',
                getenv('MYSQL_HOST') ?: 'mysql',
                (int) (getenv('MYSQL_PORT') ?: '3306'),
                getenv('MYSQL_DATABASE') ?: 'renesans',
                getenv('MYSQL_USER') ?: 'renesans',
                benchmarkRequiredEnv('MYSQL_PASSWORD'),
                [
                    'connect_timeout' => 2.0,
                    'request_timeout' => 5.0,
                    'sslmode' => 'disable',
                ],
            ),
            'warmup' => $quick ? 3 : 5,
        ],
    ];

    foreach ($driverConfigs as $driverLabel => $config) {
        $package = 'auth-storage-' . $driverLabel;
        $prefix = 'b' . bin2hex(random_bytes(4)) . '_';
        $sqliteFile = null;

        try {
            $options = $config['options'] === null ? null : $config['options']();

            if ($options === null) {
                $sqliteFile = sys_get_temp_dir() . '/renesans-auth-storage-bench-' . bin2hex(random_bytes(8)) . '.sqlite';
                $options = new ConnectionOptions('sqlite', database: $sqliteFile);
            }

            $connection = $config['driver']->connect($options, Loop::get());
        } catch (Throwable $error) {
            $reason = 'service unavailable: ' . $error->getMessage();

            foreach ($scenarioNames as $scenarioName) {
                $emit([
                    'benchmark' => 'auth_storage.' . $driverLabel . '.' . $scenarioName,
                    'package' => $package,
                    'skipped' => true,
                    'reason' => $reason,
                ]);
            }

            if ($sqliteFile !== null) {
                foreach ([$sqliteFile, $sqliteFile . '-wal', $sqliteFile . '-shm', $sqliteFile . '-journal'] as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            }

            continue;
        }

        $schema = new AuthSchema($prefix);
        $warmup = $config['warmup'];
        $bench = static function (string $name, string $notes, callable $operation) use (
            $runBench,
            $driverLabel,
            $package,
            $warmup,
        ): void {
            $runBench('auth_storage.' . $driverLabel . '.' . $name, $package, $notes, $warmup, $operation);
        };

        try {
            $schema->create($connection);

            $clientStore = new DatabaseClientStore($connection, $prefix, $clockFn);
            $client = Client::public(
                'bench-client',
                ['https://bench.example/cb'],
                ['openid', 'profile'],
                ['authorization_code', 'refresh_token'],
                'Bench Client',
            );
            $bench(
                'oauth2_client_save_find',
                'ClientStore save + find',
                static function () use ($clientStore, $client): void {
                    $clientStore->save($client);
                    $clientStore->find('bench-client');
                },
            );

            $codeStore = new DatabaseAuthorizationCodeStore($connection, $prefix, $clockFn);
            $code = new AuthorizationCode(
                codeHash: 'bench-code',
                clientId: 'bench-client',
                userId: 'bench-user',
                redirectUri: 'https://bench.example/cb',
                scopes: new ScopeSet(['openid', 'profile']),
                expiresAt: $clock + 3600,
                codeChallenge: 'bench-challenge-pkce',
                codeChallengeMethod: 'S256',
                nonce: 'bench-nonce',
                authTime: $clock - 10,
                createdAt: $clock,
            );
            $bench(
                'oauth2_code_save_consume',
                'AuthorizationCodeStore save + consume',
                static function () use ($codeStore, $code): void {
                    $codeStore->save($code);
                    $codeStore->consume('bench-code');
                },
            );

            $accessStore = new DatabaseAccessTokenStore($connection, $prefix, $clockFn);
            $accessRaw = TokenGenerator::generate();
            $accessHash = TokenGenerator::hash($accessRaw);
            $access = new AccessToken(
                tokenHash: $accessHash,
                clientId: 'bench-client',
                userId: 'bench-user',
                scopes: new ScopeSet(['openid']),
                expiresAt: $clock + 3600,
                createdAt: $clock,
                tokenType: 'Bearer',
                jti: 'bench-jti',
                familyId: 'bench-family',
            );
            $bench(
                'access_token_save_find_revoke_family',
                'AccessTokenStore save + findByHash + revokeFamily + findByHash',
                static function () use ($accessStore, $access, $accessHash): void {
                    $accessStore->save($access);
                    $accessStore->findByHash($accessHash);
                    $accessStore->revokeFamily('bench-family');
                    $accessStore->findByHash($accessHash);
                },
            );

            $refreshStore = new DatabaseRefreshTokenStore($connection, $prefix, $clockFn);
            $refreshHash1 = TokenGenerator::hash(TokenGenerator::generate());
            $refreshHash2 = TokenGenerator::hash(TokenGenerator::generate());
            $refresh1 = new RefreshToken(
                tokenHash: $refreshHash1,
                clientId: 'bench-client',
                userId: 'bench-user',
                scopes: new ScopeSet(['openid']),
                expiresAt: $clock + 3600,
                createdAt: $clock,
                familyId: 'bench-family',
            );
            $refresh2 = new RefreshToken(
                tokenHash: $refreshHash2,
                clientId: 'bench-client',
                userId: 'bench-user',
                scopes: new ScopeSet(['openid']),
                expiresAt: $clock + 3600,
                createdAt: $clock + 1,
                familyId: 'bench-family',
                parentTokenHash: $refreshHash1,
            );
            $bench(
                'refresh_token_save_find_rotate_revoke_family',
                'RefreshTokenStore save + find + rotation save + find + revokeFamily + find',
                static function () use ($refreshStore, $refresh1, $refresh2, $refreshHash1, $refreshHash2): void {
                    $refreshStore->save($refresh1);
                    $refreshStore->findByHash($refreshHash1);
                    $refreshStore->save($refresh2);
                    $refreshStore->findByHash($refreshHash2);
                    $refreshStore->revokeFamily('bench-family');
                    $refreshStore->findByHash($refreshHash2);
                },
            );

            $credentialStore = new DatabaseCredentialStore($connection, $prefix, $clockFn);
            $credential = new Credential(
                credentialId: 'AQID',
                userId: 'bench-user',
                publicKeyCose: 'BAUG',
                userName: 'bench',
                displayName: 'Bench User',
                signCount: 1,
                aaguid: str_repeat('ab', 16),
                transports: ['usb', 'nfc'],
                createdAt: $clock,
                updatedAt: $clock,
                backupEligible: true,
                backupState: false,
            );
            $bench(
                'webauthn_credential_save_find_update',
                'CredentialStore save + findByCredentialId + updateSignCount + findByUserId',
                static function () use ($credentialStore, $credential): void {
                    $credentialStore->save($credential);
                    $credentialStore->findByCredentialId('AQID');
                    $credentialStore->updateSignCount('AQID', 2);
                    $credentialStore->findByUserId('bench-user');
                },
            );

            $challengeStore = new DatabaseChallengeStore($connection, $prefix, $clockFn);
            $challenge = new ChallengeData(
                type: 'registration',
                userId: 'bench-user',
                allowCredentials: ['AQID'],
                rpId: 'bench.example',
                createdAt: $clock,
                expiresAt: $clock + 60,
                metadata: ['userName' => 'bench'],
                challenge: 'bench-challenge',
            );
            $bench(
                'webauthn_challenge_store_consume',
                'ChallengeStore store + consume',
                static function () use ($challengeStore, $challenge, $clock): void {
                    $challengeStore->store('bench-challenge', $challenge, 60);
                    $challengeStore->consume('bench-challenge', $clock);
                },
            );

            $secretEncrypter = Encrypter::fromSecret(
                'renesans-two-factor-bench-secret-0123456789abcdef',
                'bench-key',
            );
            $twoFactorStore = new DatabaseTwoFactorStore(
                $connection,
                $prefix,
                $clockFn,
                static fn (string $plaintext, string $aad): string => $secretEncrypter->encrypt($plaintext, $aad),
                static fn (string $ciphertext, string $aad): string => $secretEncrypter->decrypt($ciphertext, $aad),
            );
            $bench(
                'two_factor_store_secret',
                'TwoFactorStore storeSecret + getSecret + storePendingSecret + getPendingSecret',
                static function () use ($twoFactorStore): void {
                    $twoFactorStore->storeSecret('bench-user', 'bench-secret-bytes');
                    $twoFactorStore->getSecret('bench-user');
                    $twoFactorStore->storePendingSecret('bench-user', 'bench-pending-bytes');
                    $twoFactorStore->getPendingSecret('bench-user');
                },
            );

            $recoveryHasher = new PasswordHasher(new PasswordHasherOptions(
                algorithm: PasswordAlgorithm::Bcrypt,
                memoryCost: 1024,
                timeCost: 1,
                threads: 1,
                bcryptCost: 4,
            ));
            $recoveryManager = new RecoveryCodeManager(
                $recoveryHasher,
                new RecoveryCodeOptions(count: 2, length: 8, segments: 2),
            );
            $recoveryHashes = [
                $recoveryHasher->hash('ABCDEFGH'),
                $recoveryHasher->hash('IJKLMNOP'),
            ];
            $recoveryStore = new DatabaseRecoveryCodeStore($connection, $recoveryManager, $prefix, $clockFn);
            $bench(
                'two_factor_recovery_store_consume',
                'RecoveryCodeStore store + consume (low-cost bcrypt verify)',
                static function () use ($recoveryStore, $recoveryHashes): void {
                    $recoveryStore->store('bench-user', $recoveryHashes);
                    $recoveryStore->consume('bench-user', 'ABCD-EFGH');
                },
            );

            $timeStepStore = new DatabaseTimeStepStore($connection, $prefix, $clockFn);
            $step = 0;
            $bench(
                'two_factor_timestep_reserve',
                'TimeStepStore reserve + cleanup',
                static function () use ($timeStepStore, &$step): void {
                    $step++;
                    $timeStepStore->reserve('bench-user', $step, 1_900_000_000);
                    $timeStepStore->cleanup(1_900_000_000);
                },
            );

            $rememberStore = new DatabaseRememberTokenStore($connection, $prefix, $clockFn);
            $remember = new RememberToken('bench-selector', 'bench-user', 'bench-validator-hash', $clock + 3600);
            $bench(
                'remember_token_save_find',
                'RememberTokenStore save + find',
                static function () use ($rememberStore, $remember): void {
                    $rememberStore->save($remember);
                    $rememberStore->find('bench-selector');
                },
            );

            $apiStore = new DatabaseApiTokenStore($connection, $prefix, $clockFn);
            $apiToken = new ApiToken(
                id: 'bench-api',
                name: 'Bench Token',
                userId: 'bench-user',
                permissions: ['posts:read', 'posts:write'],
                expiresAt: $clock + 3600,
                lastUsedAt: null,
                revokedAt: null,
                createdAt: $clock,
                metadata: ['client' => 'bench'],
                tokenHash: 'bench-api-hash',
                fingerprint: 'bench-api-fingerprint',
            );
            $bench(
                'api_token_save_find_touch_list_revoke',
                'ApiTokenStore save + findBySelector + touchLastUsed + listForUser + revoke',
                static function () use ($apiStore, $apiToken, $clock): void {
                    $apiStore->save($apiToken);
                    $apiStore->findBySelector('bench-api');
                    $apiStore->touchLastUsed('bench-api', $clock + 5);
                    $apiStore->listForUser('bench-user');
                    $apiStore->revoke('bench-api', $clock + 10);
                },
            );

            $passwordResetStore = new DatabasePasswordResetStore($connection, $prefix, $clockFn);
            $passwordReset = new PasswordResetToken('bench-user', 'bench-reset-hash', $clock + 3600, $clock);
            $bench(
                'password_reset_save_consume',
                'PasswordResetStore save + consume',
                static function () use ($passwordResetStore, $passwordReset, $clock): void {
                    $passwordResetStore->save($passwordReset);
                    $passwordResetStore->consume('bench-reset-hash', $clock);
                },
            );

            $emailStore = new DatabaseEmailVerificationStore($connection, $prefix, $clockFn);
            $emailToken = new EmailVerificationToken('bench-user', 'bench-email-hash', $clock + 3600, $clock);
            $bench(
                'email_verification_save_consume',
                'EmailVerificationStore save + consume',
                static function () use ($emailStore, $emailToken, $clock): void {
                    $emailStore->save($emailToken);
                    $emailStore->consume('bench-email-hash', $clock);
                },
            );
        } catch (Throwable $error) {
            $emit([
                'benchmark' => 'auth_storage.' . $driverLabel . '.setup',
                'package' => $package,
                'skipped' => true,
                'reason' => $error::class . ': ' . $error->getMessage(),
            ]);
        } finally {
            try {
                if (!$connection->isClosed()) {
                    $schema->drop($connection);
                }
            } catch (Throwable) {
            }

            try {
                if (!$connection->isClosed()) {
                    $connection->close();
                }
            } catch (Throwable) {
            }

            if ($sqliteFile !== null) {
                foreach ([$sqliteFile, $sqliteFile . '-wal', $sqliteFile . '-shm', $sqliteFile . '-journal'] as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            }
        }
    }
});
