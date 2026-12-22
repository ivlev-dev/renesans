<?php

declare(strict_types=1);

namespace App\Provider\Auth;

use App\Provider\ConfigHelper;
use Renesans\Application\Application;
use Renesans\DI\Container;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\Password\PasswordPolicy;

/**
 * Registers Password auth services in the application container.
 */
final class PasswordRegistrar
{
    public function register(Application $app, Container $container): void
    {
        $container->singleton(PasswordHasher::class, static function () use ($app): PasswordHasher {
            return new PasswordHasher(new PasswordHasherOptions(
                memoryCost: ConfigHelper::intConfig($app, 'auth.password.argon2_memory', 65536),
                timeCost: ConfigHelper::intConfig($app, 'auth.password.argon2_time', 4),
                threads: ConfigHelper::intConfig($app, 'auth.password.argon2_threads', 2),
            ));
        });

        $container->singleton(PasswordPolicy::class, static function () use ($app): PasswordPolicy {
            $maxLength = ConfigHelper::nullableIntConfig($app, 'auth.password.policy.max_length', 128);

            return new PasswordPolicy(
                minLength: ConfigHelper::intConfig($app, 'auth.password.policy.min_length', 8),
                maxLength: $maxLength,
                requireUppercase: ConfigHelper::boolConfig($app, 'auth.password.policy.require_uppercase', true),
                requireLowercase: ConfigHelper::boolConfig($app, 'auth.password.policy.require_lowercase', true),
                requireDigit: ConfigHelper::boolConfig($app, 'auth.password.policy.require_digit', true),
                requireSymbol: ConfigHelper::boolConfig($app, 'auth.password.policy.require_symbol', false),
                forbidWhitespace: ConfigHelper::boolConfig($app, 'auth.password.policy.forbid_whitespace', false),
            );
        });
    }
}
