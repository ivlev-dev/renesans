<?php

declare(strict_types=1);

namespace Renesans\Bindings\RateLimit\Internal;

use Renesans\Application\Application;
use Renesans\DI\Container;
use Renesans\RateLimit\InvalidRateLimitException;
use Renesans\RateLimit\RateLimitKeyResolverInterface;
use Renesans\RateLimit\RateLimitMiddleware;
use Renesans\RateLimit\RateLimitMiddlewareOptions;
use Renesans\RateLimit\RateLimitStoreInterface;
use Renesans\RateLimit\RateLimiter;

/**
 * @internal
 */
final class MiddlewareRegistrar
{
    /**
     * @param array<array-key, mixed> $config
     */
    public static function registerOptions(Application $app, array $config, Container $container): void
    {
        if ($container->isRegistered(RateLimitMiddlewareOptions::class)) {
            return;
        }

        $options = $config['options'] ?? null;

        if ($options !== null) {
            if (!$options instanceof RateLimitMiddlewareOptions) {
                throw new InvalidRateLimitException("Configuration 'rate_limit.options' must be a " . RateLimitMiddlewareOptions::class . ' instance');
            }

            $container->value(RateLimitMiddlewareOptions::class, $options);

            return;
        }

        $container->singleton(
            RateLimitMiddlewareOptions::class,
            static function (Application $app) use ($config): RateLimitMiddlewareOptions {
                $includeLegacyHeaders = ConfigReader::boolOption($config, 'include_legacy_headers', false);
                $skipOptions = ConfigReader::boolOption($config, 'skip_options', false);
                $keyPrefix = ConfigReader::stringOption($config, 'key_prefix', 'rate_limit:');
                $onExceeded = ConfigReader::resolveOptionalCallable($app, $config['on_exceeded'] ?? null, 'rate_limit.on_exceeded');

                return new RateLimitMiddlewareOptions(
                    includeLegacyHeaders: $includeLegacyHeaders,
                    skipOptions: $skipOptions,
                    keyPrefix: $keyPrefix,
                    onExceeded: $onExceeded,
                );
            },
        );
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public static function registerLimiter(Application $app, array $config, Container $container): void
    {
        if ($container->isRegistered(RateLimiter::class)) {
            return;
        }

        $limiter = $config['limiter'] ?? null;

        if ($limiter !== null) {
            if (!$limiter instanceof RateLimiter) {
                throw new InvalidRateLimitException("Configuration 'rate_limit.limiter' must be a " . RateLimiter::class . ' instance');
            }

            $container->value(RateLimiter::class, $limiter);

            return;
        }

        ConfigReader::assertOptionalCallableShape($config['clock'] ?? null, 'rate_limit.clock');

        $container->singleton(RateLimiter::class, static function (Application $app) use ($config): RateLimiter {
            $store = $app->getContainer()->get(RateLimitStoreInterface::class);

            if (!$store instanceof RateLimitStoreInterface) {
                throw new InvalidRateLimitException('Container service ' . RateLimitStoreInterface::class . ' is invalid');
            }

            $clock = ConfigReader::resolveOptionalCallable($app, $config['clock'] ?? null, 'rate_limit.clock');

            return new RateLimiter($store, $clock);
        });
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public static function registerMiddleware(Application $app, array $config, Container $container): void
    {
        if ($container->isRegistered(RateLimitMiddleware::class)) {
            return;
        }

        $middleware = $config['middleware'] ?? null;

        if ($middleware !== null) {
            if (!$middleware instanceof RateLimitMiddleware) {
                throw new InvalidRateLimitException("Configuration 'rate_limit.middleware' must be a " . RateLimitMiddleware::class . ' instance');
            }

            $container->value(RateLimitMiddleware::class, $middleware);

            return;
        }

        $container->singleton(
            RateLimitMiddleware::class,
            static function (Application $app) use ($config): RateLimitMiddleware {
                $container = $app->getContainer();
                $limiter = $container->get(RateLimiter::class);

                if (!$limiter instanceof RateLimiter) {
                    throw new InvalidRateLimitException('Container service ' . RateLimiter::class . ' is invalid');
                }

                $keyResolver = $container->get(RateLimitKeyResolverInterface::class);

                if (!$keyResolver instanceof RateLimitKeyResolverInterface) {
                    throw new InvalidRateLimitException('Container service ' . RateLimitKeyResolverInterface::class . ' is invalid');
                }

                $options = $container->get(RateLimitMiddlewareOptions::class);

                if (!$options instanceof RateLimitMiddlewareOptions) {
                    throw new InvalidRateLimitException('Container service ' . RateLimitMiddlewareOptions::class . ' is invalid');
                }

                $rules = RuleCompiler::buildRuleSpec($app, $config);
                $onExceeded = array_key_exists('on_exceeded', $config) && $config['on_exceeded'] !== null
                    ? ConfigReader::resolveCallable($app, $config['on_exceeded'], 'rate_limit.on_exceeded')
                    : null;

                return new RateLimitMiddleware($limiter, $rules, $keyResolver, $onExceeded, $options);
            },
        );
    }
}
