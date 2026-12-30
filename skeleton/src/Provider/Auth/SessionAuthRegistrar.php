<?php

declare(strict_types=1);

namespace App\Provider\Auth;

use App\Provider\ConfigHelper;
use InvalidArgumentException;
use Renesans\Application\Application;
use Renesans\Auth\ApiTokenGuard;
use Renesans\Auth\ApiTokenManager;
use Renesans\Auth\ApiTokenOptions;
use Renesans\Auth\ApiTokenStoreInterface;
use Renesans\Auth\AuthManager;
use Renesans\Auth\Rbac\Gate;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\RememberMeManager;
use Renesans\Auth\RememberMeOptions;
use Renesans\Auth\RememberTokenStoreInterface;
use Renesans\Auth\SessionGuard;
use Renesans\Auth\UserProviderInterface;
use Renesans\Cookie\SameSite;
use Renesans\DI\Container;
use Renesans\Password\PasswordHasher;

/**
 * Registers SessionAuth auth services in the application container.
 */
final class SessionAuthRegistrar
{
    public function register(Application $app, Container $container): void
    {
        $container->singleton(RememberMeOptions::class, static function () use ($app): RememberMeOptions {
            $sameSite = match (strtolower(ConfigHelper::stringConfig($app, 'auth.remember.same_site', 'lax'))) {
                'strict' => SameSite::Strict,
                'none' => SameSite::None,
                'lax' => SameSite::Lax,
                default => throw new InvalidArgumentException('Invalid auth.remember.same_site configuration.'),
            };

            return new RememberMeOptions(
                cookieName: ConfigHelper::stringConfig($app, 'auth.remember.cookie_name', 'renesans_remember'),
                lifetime: ConfigHelper::intConfig($app, 'auth.remember.lifetime', 2592000),
                secure: ConfigHelper::boolConfig($app, 'auth.remember.secure', false),
                httpOnly: ConfigHelper::boolConfig($app, 'auth.remember.http_only', true),
                sameSite: $sameSite,
                path: ConfigHelper::stringConfig($app, 'auth.remember.path', '/'),
            );
        });

        $container->singleton(RememberMeManager::class, static function () use ($container): RememberMeManager {
            $store = $container->get(RememberTokenStoreInterface::class);
            $provider = $container->get(UserProviderInterface::class);
            $options = $container->get(RememberMeOptions::class);

            if (!$store instanceof RememberTokenStoreInterface
                || !$provider instanceof UserProviderInterface
                || !$options instanceof RememberMeOptions
            ) {
                throw new InvalidArgumentException('Remember-me services are invalid.');
            }

            return new RememberMeManager($store, $provider, $options);
        });

        $container->singleton(ApiTokenOptions::class, static function () use ($app): ApiTokenOptions {
            return new ApiTokenOptions(
                prefix: ConfigHelper::stringConfig($app, 'auth.api_tokens.prefix', 'rnsp_'),
                defaultTtl: ConfigHelper::nullableIntConfig($app, 'auth.api_tokens.default_ttl', ApiTokenOptions::DEFAULT_TTL)
                    ?? ApiTokenOptions::DEFAULT_TTL,
            );
        });

        $container->singleton(ApiTokenManager::class, static function () use ($container): ApiTokenManager {
            $store = $container->get(ApiTokenStoreInterface::class);
            $options = $container->get(ApiTokenOptions::class);

            if (!$store instanceof ApiTokenStoreInterface || !$options instanceof ApiTokenOptions) {
                throw new InvalidArgumentException('API token services are invalid.');
            }

            return new ApiTokenManager($store, $options);
        });

        $container->singleton(ApiTokenGuard::class, static function () use ($container): ApiTokenGuard {
            $manager = $container->get(ApiTokenManager::class);
            $provider = $container->get(UserProviderInterface::class);

            if (!$manager instanceof ApiTokenManager || !$provider instanceof UserProviderInterface) {
                throw new InvalidArgumentException('API token guard services are invalid.');
            }

            return new ApiTokenGuard($manager, $provider);
        });

        $container->singleton(SessionGuard::class, static function () use ($app, $container): SessionGuard {
            $provider = $container->get(UserProviderInterface::class);

            if (!$provider instanceof UserProviderInterface) {
                throw new InvalidArgumentException('User provider service is invalid.');
            }

            return new SessionGuard($provider, ConfigHelper::stringConfig($app, 'auth.session_key', 'auth.user_id'));
        });

        $container->singleton(PasswordAuthenticator::class, static function () use ($container): PasswordAuthenticator {
            $provider = $container->get(UserProviderInterface::class);
            $hasher = $container->get(PasswordHasher::class);

            if (!$provider instanceof UserProviderInterface || !$hasher instanceof PasswordHasher) {
                throw new InvalidArgumentException('Password authenticator services are invalid.');
            }

            return new PasswordAuthenticator($provider, $hasher);
        });

        $container->singleton(AuthManager::class, static function () use ($container): AuthManager {
            $sessionGuard = $container->get(SessionGuard::class);
            $authenticator = $container->get(PasswordAuthenticator::class);
            $rememberMe = $container->get(RememberMeManager::class);
            $gate = $container->get(Gate::class);
            $apiTokenGuard = $container->get(ApiTokenGuard::class);

            if (!$sessionGuard instanceof SessionGuard
                || !$authenticator instanceof PasswordAuthenticator
                || !$rememberMe instanceof RememberMeManager
                || !$gate instanceof Gate
                || !$apiTokenGuard instanceof ApiTokenGuard
            ) {
                throw new InvalidArgumentException('Auth manager services are invalid.');
            }

            return new AuthManager(
                $sessionGuard,
                $authenticator,
                null,
                $rememberMe,
                $gate,
                $apiTokenGuard,
            );
        });
    }
}
