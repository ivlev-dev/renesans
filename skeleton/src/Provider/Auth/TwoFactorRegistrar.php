<?php

declare(strict_types=1);

namespace App\Provider\Auth;

use App\Provider\ConfigHelper;
use InvalidArgumentException;
use Renesans\Application\Application;
use Renesans\Auth\AuthManager;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\DI\Container;
use Renesans\Password\PasswordHasher;
use Renesans\TwoFactor\RecoveryCodeStoreInterface;
use Renesans\TwoFactor\SessionTwoFactorChallengeStore;
use Renesans\TwoFactor\TimeStepStoreInterface;
use Renesans\TwoFactor\TwoFactorChallengeManager;
use Renesans\TwoFactor\TwoFactorLoginService;
use Renesans\TwoFactor\TwoFactorManager;
use Renesans\TwoFactor\TwoFactorOptions;
use Renesans\TwoFactor\TwoFactorStoreInterface;

/**
 * Registers TwoFactor auth services in the application container.
 */
final class TwoFactorRegistrar
{
    public function register(Application $app, Container $container): void
    {
        $container->singleton(TwoFactorOptions::class, static function () use ($app): TwoFactorOptions {
            $pepper = $app->env('APP_KEY', '');
            $pepper = is_string($pepper) && trim($pepper) !== '' ? $pepper : null;

            return new TwoFactorOptions(
                recoveryPepper: $pepper,
                issuer: ConfigHelper::stringConfig($app, 'auth.two_factor.issuer', 'Renesans'),
                digits: ConfigHelper::intConfig($app, 'auth.two_factor.digits', 6),
                period: ConfigHelper::intConfig($app, 'auth.two_factor.period', 30),
                window: ConfigHelper::intConfig($app, 'auth.two_factor.window', 1),
                recoveryCount: ConfigHelper::intConfig($app, 'auth.two_factor.recovery_count', 10),
                recoveryLength: ConfigHelper::intConfig($app, 'auth.two_factor.recovery_length', 10),
                recoverySegments: ConfigHelper::intConfig($app, 'auth.two_factor.recovery_segments', 2),
                challengeTtl: ConfigHelper::intConfig($app, 'auth.two_factor.challenge_ttl', 300),
                maxAttempts: ConfigHelper::intConfig($app, 'auth.two_factor.max_attempts', 5),
                secretBytes: ConfigHelper::intConfig($app, 'auth.two_factor.secret_bytes', 20),
            );
        });

        $container->singleton(TwoFactorManager::class, static function () use ($container): TwoFactorManager {
            $options = $container->get(TwoFactorOptions::class);
            $store = $container->get(TwoFactorStoreInterface::class);
            $recoveryStore = $container->get(RecoveryCodeStoreInterface::class);
            $hasher = $container->get(PasswordHasher::class);
            $timeStepStore = $container->get(TimeStepStoreInterface::class);

            if (!$options instanceof TwoFactorOptions
                || !$store instanceof TwoFactorStoreInterface
                || !$recoveryStore instanceof RecoveryCodeStoreInterface
                || !$hasher instanceof PasswordHasher
                || !$timeStepStore instanceof TimeStepStoreInterface
            ) {
                throw new InvalidArgumentException('Two-factor services are invalid.');
            }

            return TwoFactorManager::create($options, $store, $recoveryStore, $hasher, $timeStepStore);
        });

        $container->singleton(SessionTwoFactorChallengeStore::class, static fn (): SessionTwoFactorChallengeStore => new SessionTwoFactorChallengeStore());

        $container->singleton(TwoFactorChallengeManager::class, static function () use ($container): TwoFactorChallengeManager {
            $options = $container->get(TwoFactorOptions::class);
            $store = $container->get(SessionTwoFactorChallengeStore::class);

            if (!$options instanceof TwoFactorOptions || !$store instanceof SessionTwoFactorChallengeStore) {
                throw new InvalidArgumentException('Two-factor challenge services are invalid.');
            }

            return new TwoFactorChallengeManager($options, $store);
        });

        $container->singleton(TwoFactorLoginService::class, static function () use ($container): TwoFactorLoginService {
            $twoFactor = $container->get(TwoFactorManager::class);
            $challenges = $container->get(TwoFactorChallengeManager::class);
            $authenticator = $container->get(PasswordAuthenticator::class);
            $authManager = $container->get(AuthManager::class);

            if (!$twoFactor instanceof TwoFactorManager
                || !$challenges instanceof TwoFactorChallengeManager
                || !$authenticator instanceof PasswordAuthenticator
                || !$authManager instanceof AuthManager
            ) {
                throw new InvalidArgumentException('Two-factor login services are invalid.');
            }

            return new TwoFactorLoginService($twoFactor, $challenges, $authenticator, $authManager);
        });
    }
}
