<?php

declare(strict_types=1);

namespace App\Provider\Auth;

use App\Entity\User;
use App\Provider\ConfigHelper;
use DateTimeImmutable;
use InvalidArgumentException;
use Renesans\Application\Application;
use Renesans\Auth\ApiTokenManager;
use Renesans\Auth\EmailVerificationManager;
use Renesans\Auth\EmailVerificationOptions;
use Renesans\Auth\EmailVerificationStoreInterface;
use Renesans\Auth\PasswordResetManager;
use Renesans\Auth\PasswordResetOptions;
use Renesans\Auth\PasswordResetStoreInterface;
use Renesans\Auth\RememberMeManager;
use Renesans\Auth\UserInterface;
use Renesans\Auth\UserProviderInterface;
use Renesans\DI\Container;
use Renesans\Orm\EntityManager;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordPolicy;
use Renesans\Session\SessionManager;

/**
 * Registers PasswordReset auth services in the application container.
 */
final class PasswordResetRegistrar
{
    public function register(Application $app, Container $container): void
    {
        $container->singleton(PasswordResetOptions::class, static function () use ($app): PasswordResetOptions {
            return new PasswordResetOptions(
                ttl: ConfigHelper::intConfig($app, 'auth.password_reset.ttl', 3600),
                tokenBytes: ConfigHelper::intConfig($app, 'auth.password_reset.token_bytes', 32),
            );
        });

        $container->singleton(PasswordResetManager::class, static function () use ($app, $container): PasswordResetManager {
            $store = $container->get(PasswordResetStoreInterface::class);
            $provider = $container->get(UserProviderInterface::class);
            $hasher = $container->get(PasswordHasher::class);
            $policy = $container->get(PasswordPolicy::class);
            $options = $container->get(PasswordResetOptions::class);
            $rememberMe = $container->get(RememberMeManager::class);
            $apiTokens = $container->get(ApiTokenManager::class);
            $sessionManager = $container->get(SessionManager::class);

            if (!$store instanceof PasswordResetStoreInterface
                || !$provider instanceof UserProviderInterface
                || !$hasher instanceof PasswordHasher
                || !$policy instanceof PasswordPolicy
                || !$options instanceof PasswordResetOptions
                || !$rememberMe instanceof RememberMeManager
                || !$apiTokens instanceof ApiTokenManager
                || !$sessionManager instanceof SessionManager
            ) {
                throw new InvalidArgumentException('Password reset services are invalid.');
            }

            $sessionKey = ConfigHelper::stringConfig($app, 'auth.session_key', 'auth.user_id');

            return new PasswordResetManager(
                $store,
                $provider,
                $hasher,
                $policy,
                $options,
                revokers: [
                    static function (string $userId) use ($rememberMe): void {
                        $rememberMe->clearForUser($userId);
                    },
                    static function (string $userId) use ($apiTokens): void {
                        $apiTokens->revokeAllForUser($userId);
                    },
                    static function (string $userId) use ($sessionManager, $sessionKey): void {
                        $sessionManager->destroyForUser($userId, $sessionKey);
                    },
                ],
            );
        });

        $container->singleton(EmailVerificationOptions::class, static function () use ($app): EmailVerificationOptions {
            return new EmailVerificationOptions(
                ttl: ConfigHelper::intConfig($app, 'auth.email_verification.ttl', 86400),
                tokenBytes: ConfigHelper::intConfig($app, 'auth.email_verification.token_bytes', 32),
            );
        });

        $container->singleton(EmailVerificationManager::class, static function () use ($container): EmailVerificationManager {
            $store = $container->get(EmailVerificationStoreInterface::class);
            $provider = $container->get(UserProviderInterface::class);
            $options = $container->get(EmailVerificationOptions::class);
            $entityManager = $container->get(EntityManager::class);

            if (!$store instanceof EmailVerificationStoreInterface
                || !$provider instanceof UserProviderInterface
                || !$options instanceof EmailVerificationOptions
                || !$entityManager instanceof EntityManager
            ) {
                throw new InvalidArgumentException('Email verification services are invalid.');
            }

            return new EmailVerificationManager(
                $store,
                $provider,
                $options,
                null,
                static function (UserInterface $user) use ($entityManager): void {
                    if (!$user instanceof User) {
                        return;
                    }

                    if ($user->getEmailVerifiedAt() !== null) {
                        return;
                    }

                    $user->setEmailVerifiedAt(new DateTimeImmutable());
                    $entityManager->persist($user);
                    $entityManager->flush();
                },
            );
        });
    }
}
