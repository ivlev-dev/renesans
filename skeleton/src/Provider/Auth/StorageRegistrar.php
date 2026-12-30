<?php

declare(strict_types=1);

namespace App\Provider\Auth;

use App\Provider\ConfigHelper;
use InvalidArgumentException;
use Renesans\Application\Application;
use Renesans\AuthStorage\DatabaseApiTokenStore;
use Renesans\AuthStorage\DatabaseChallengeStore;
use Renesans\AuthStorage\DatabaseCredentialStore;
use Renesans\AuthStorage\DatabaseEmailVerificationStore;
use Renesans\AuthStorage\DatabasePasswordResetStore;
use Renesans\AuthStorage\DatabaseRecoveryCodeStore;
use Renesans\AuthStorage\DatabaseRememberTokenStore;
use Renesans\AuthStorage\DatabaseTimeStepStore;
use Renesans\AuthStorage\DatabaseTwoFactorStore;
use Renesans\AuthStorage\RateLimit\DatabaseRateLimitStore;
use Renesans\Auth\ApiTokenStoreInterface;
use Renesans\Auth\EmailVerificationStoreInterface;
use Renesans\Auth\PasswordResetStoreInterface;
use Renesans\Auth\RememberTokenStoreInterface;
use Renesans\DI\Container;
use Renesans\Encryption\Encrypter;
use Renesans\Password\PasswordHasher;
use Renesans\TwoFactor\RecoveryCodeManager;
use Renesans\TwoFactor\RecoveryCodeOptions;
use Renesans\TwoFactor\RecoveryCodeStoreInterface;
use Renesans\TwoFactor\TimeStepStoreInterface;
use Renesans\TwoFactor\TwoFactorStoreInterface;
use Renesans\WebAuthn\ChallengeStoreInterface;
use Renesans\WebAuthn\CredentialStoreInterface;

/**
 * Registers Storage auth services in the application container.
 */
final class StorageRegistrar
{
    public function register(Application $app, Container $container, string $tablePrefix): void
    {
        $container->singleton(RecoveryCodeOptions::class, static function () use ($app): RecoveryCodeOptions {
            $pepper = $app->env('APP_KEY', '');
            $pepper = is_string($pepper) && trim($pepper) !== '' ? $pepper : null;

            return new RecoveryCodeOptions(
                count: ConfigHelper::intConfig($app, 'auth.two_factor.recovery_count', 10),
                length: ConfigHelper::intConfig($app, 'auth.two_factor.recovery_length', 10),
                segments: ConfigHelper::intConfig($app, 'auth.two_factor.recovery_segments', 2),
                pepper: $pepper,
            );
        });

        $container->singleton(RecoveryCodeManager::class, static function () use ($container): RecoveryCodeManager {
            $hasher = $container->get(PasswordHasher::class);
            $options = $container->get(RecoveryCodeOptions::class);

            if (!$hasher instanceof PasswordHasher || !$options instanceof RecoveryCodeOptions) {
                throw new InvalidArgumentException('Recovery code services are invalid.');
            }

            return new RecoveryCodeManager($hasher, $options);
        });

        $container->singleton(DatabaseRateLimitStore::class, static function () use ($container, $tablePrefix): DatabaseRateLimitStore {
            return new DatabaseRateLimitStore(ConfigHelper::connection($container), $tablePrefix);
        });

        $container->singleton(DatabaseRememberTokenStore::class, static function () use ($container, $tablePrefix): DatabaseRememberTokenStore {
            return new DatabaseRememberTokenStore(ConfigHelper::connection($container), $tablePrefix);
        });
        $container->alias(RememberTokenStoreInterface::class, DatabaseRememberTokenStore::class);

        $container->singleton(DatabaseApiTokenStore::class, static function () use ($container, $tablePrefix): DatabaseApiTokenStore {
            return new DatabaseApiTokenStore(ConfigHelper::connection($container), $tablePrefix);
        });
        $container->alias(ApiTokenStoreInterface::class, DatabaseApiTokenStore::class);

        $container->singleton(DatabasePasswordResetStore::class, static function () use ($container, $tablePrefix): DatabasePasswordResetStore {
            return new DatabasePasswordResetStore(ConfigHelper::connection($container), $tablePrefix);
        });
        $container->alias(PasswordResetStoreInterface::class, DatabasePasswordResetStore::class);

        $container->singleton(DatabaseEmailVerificationStore::class, static function () use ($container, $tablePrefix): DatabaseEmailVerificationStore {
            return new DatabaseEmailVerificationStore(ConfigHelper::connection($container), $tablePrefix);
        });
        $container->alias(EmailVerificationStoreInterface::class, DatabaseEmailVerificationStore::class);

        $container->singleton(Encrypter::class, static function () use ($app): Encrypter {
            $key = trim($app->env('APP_KEY', '') ?? '');

            if (strlen($key) < 32) {
                throw new InvalidArgumentException(
                    "Configuration 'APP_KEY' must be set to at least 32 characters to encrypt two-factor secrets at rest.",
                );
            }

            return Encrypter::fromSecret($key, 'default');
        });

        $container->singleton(DatabaseTwoFactorStore::class, static function () use ($container, $tablePrefix): DatabaseTwoFactorStore {
            $encrypter = $container->get(Encrypter::class);

            if (!$encrypter instanceof Encrypter) {
                throw new InvalidArgumentException('Encrypter service is invalid.');
            }

            return new DatabaseTwoFactorStore(
                ConfigHelper::connection($container),
                $tablePrefix,
                null,
                static fn (string $plaintext, string $aad): string => $encrypter->encrypt($plaintext, $aad),
                static fn (string $ciphertext, string $aad): string => $encrypter->decrypt($ciphertext, $aad),
            );
        });
        $container->alias(TwoFactorStoreInterface::class, DatabaseTwoFactorStore::class);

        $container->singleton(DatabaseRecoveryCodeStore::class, static function () use ($container, $tablePrefix): DatabaseRecoveryCodeStore {
            $manager = $container->get(RecoveryCodeManager::class);

            if (!$manager instanceof RecoveryCodeManager) {
                throw new InvalidArgumentException('RecoveryCodeManager service is invalid.');
            }

            return new DatabaseRecoveryCodeStore(ConfigHelper::connection($container), $manager, $tablePrefix);
        });
        $container->alias(RecoveryCodeStoreInterface::class, DatabaseRecoveryCodeStore::class);

        $container->singleton(DatabaseTimeStepStore::class, static function () use ($container, $tablePrefix): DatabaseTimeStepStore {
            return new DatabaseTimeStepStore(ConfigHelper::connection($container), $tablePrefix);
        });
        $container->alias(TimeStepStoreInterface::class, DatabaseTimeStepStore::class);

        $container->singleton(DatabaseChallengeStore::class, static function () use ($container, $tablePrefix): DatabaseChallengeStore {
            return new DatabaseChallengeStore(ConfigHelper::connection($container), $tablePrefix);
        });
        $container->alias(ChallengeStoreInterface::class, DatabaseChallengeStore::class);

        $container->singleton(DatabaseCredentialStore::class, static function () use ($container, $tablePrefix): DatabaseCredentialStore {
            return new DatabaseCredentialStore(ConfigHelper::connection($container), $tablePrefix);
        });
        $container->alias(CredentialStoreInterface::class, DatabaseCredentialStore::class);
    }
}
