<?php

declare(strict_types=1);

namespace Renesans\Bindings\RateLimit\Internal;

use Closure;
use Renesans\Application\Application;
use Renesans\DI\Container;
use Renesans\RateLimit\CallableKeyResolver;
use Renesans\RateLimit\ClientIpKeyResolver;
use Renesans\RateLimit\InvalidRateLimitException;
use Renesans\RateLimit\RateLimitKeyResolverInterface;
use Renesans\RateLimit\UserOrIpKeyResolver;
use Throwable;

/**
 * @internal
 */
final class KeyResolverRegistrar
{
    /**
     * @param array<array-key, mixed> $config
     */
    public static function register(Application $app, array $config, Container $container): void
    {
        if ($container->isRegistered(RateLimitKeyResolverInterface::class)) {
            return;
        }

        $resolver = array_key_exists('key_resolver', $config) ? $config['key_resolver'] : null;

        if ($resolver instanceof RateLimitKeyResolverInterface) {
            $container->value(RateLimitKeyResolverInterface::class, $resolver);

            return;
        }

        if ($resolver === null) {
            self::registerClientIpKeyResolver($config, [], $container);

            return;
        }

        if (is_string($resolver)) {
            $trimmed = trim($resolver);

            if ($trimmed === '') {
                throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver' must not be empty");
            }

            $driver = strtolower($trimmed);

            if (in_array($driver, ['client_ip', 'client-ip', 'clientip'], true)) {
                self::registerClientIpKeyResolver($config, [], $container);

                return;
            }

            if (in_array($driver, ['user_or_ip', 'user-or-ip'], true)) {
                self::registerUserOrIpKeyResolver($config, [], $container);

                return;
            }

            self::registerServiceKeyResolver($container, $trimmed);

            return;
        }

        if ($resolver instanceof Closure || is_callable($resolver)) {
            self::registerCallableKeyResolver($resolver, $container);

            return;
        }

        if (is_array($resolver)) {
            $driverRaw = $resolver['driver'] ?? null;

            if (!is_string($driverRaw) || trim($driverRaw) === '') {
                throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver.driver' must be a non-empty string");
            }

            $driver = strtolower(trim($driverRaw));

            match ($driver) {
                'client_ip', 'client-ip', 'clientip' => self::registerClientIpKeyResolver($config, $resolver, $container),
                'user_or_ip', 'user-or-ip' => self::registerUserOrIpKeyResolver($config, $resolver, $container),
                'callable' => self::registerConfiguredCallableKeyResolver($resolver, $container),
                'service', 'container' => self::registerConfiguredServiceKeyResolver($resolver, $container),
                default => throw new InvalidRateLimitException(sprintf("Unsupported rate limit key resolver driver '%s'", $driver)),
            };

            return;
        }

        throw new InvalidRateLimitException(
            "Configuration 'rate_limit.key_resolver' must be a driver string, configuration array, registered service id, callable or " . RateLimitKeyResolverInterface::class . ' instance',
        );
    }

    /**
     * @param array<array-key, mixed> $rootConfig
     * @param array<array-key, mixed> $resolverConfig
     */
    private static function registerClientIpKeyResolver(array $rootConfig, array $resolverConfig, Container $container): void
    {
        $trustedProxies = KeyResolverFactory::trustedProxiesConfig($rootConfig, $resolverConfig);

        if ($container->isRegistered(ClientIpKeyResolver::class)) {
            $container->alias(RateLimitKeyResolverInterface::class, ClientIpKeyResolver::class);

            return;
        }

        $container->singleton(
            ClientIpKeyResolver::class,
            static function () use ($trustedProxies): ClientIpKeyResolver {
                try {
                    return new ClientIpKeyResolver($trustedProxies);
                } catch (InvalidRateLimitException $error) {
                    throw $error;
                } catch (Throwable $error) {
                    throw new InvalidRateLimitException('Invalid rate limit trusted proxy configuration: ' . $error->getMessage(), 0, $error);
                }
            },
        );
        $container->alias(RateLimitKeyResolverInterface::class, ClientIpKeyResolver::class);
    }

    /**
     * @param array<array-key, mixed> $rootConfig
     * @param array<array-key, mixed> $resolverConfig
     */
    private static function registerUserOrIpKeyResolver(array $rootConfig, array $resolverConfig, Container $container): void
    {
        $userIdResolverRaw = $resolverConfig['user_id_resolver'] ?? null;
        $fallbackRaw = $resolverConfig['fallback'] ?? null;

        ConfigReader::assertOptionalCallableShape($userIdResolverRaw, 'rate_limit.key_resolver.user_id_resolver');

        if ($container->isRegistered(UserOrIpKeyResolver::class)) {
            $container->alias(RateLimitKeyResolverInterface::class, UserOrIpKeyResolver::class);

            return;
        }

        $container->singleton(
            UserOrIpKeyResolver::class,
            static function (Application $app) use ($rootConfig, $userIdResolverRaw, $fallbackRaw): UserOrIpKeyResolver {
                return KeyResolverFactory::buildUserOrIpResolver($app, $rootConfig, $userIdResolverRaw, $fallbackRaw);
            },
        );
        $container->alias(RateLimitKeyResolverInterface::class, UserOrIpKeyResolver::class);
    }

    /**
     * @param array<array-key, mixed> $resolverConfig
     */
    private static function registerConfiguredCallableKeyResolver(array $resolverConfig, Container $container): void
    {
        if (!array_key_exists('resolver', $resolverConfig) || $resolverConfig['resolver'] === null) {
            throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver.resolver' is required for the callable driver");
        }

        $callableRaw = $resolverConfig['resolver'];
        ConfigReader::assertOptionalCallableShape($callableRaw, 'rate_limit.key_resolver.resolver');

        if ($container->isRegistered(CallableKeyResolver::class)) {
            $container->alias(RateLimitKeyResolverInterface::class, CallableKeyResolver::class);

            return;
        }

        $container->singleton(
            CallableKeyResolver::class,
            static function (Application $app) use ($callableRaw): CallableKeyResolver {
                return new CallableKeyResolver(ConfigReader::resolveCallable($app, $callableRaw, 'rate_limit.key_resolver.resolver'));
            },
        );
        $container->alias(RateLimitKeyResolverInterface::class, CallableKeyResolver::class);
    }

    /**
     * @param array<array-key, mixed> $resolverConfig
     */
    private static function registerConfiguredServiceKeyResolver(array $resolverConfig, Container $container): void
    {
        $idRaw = $resolverConfig['id'] ?? $resolverConfig['service'] ?? $resolverConfig['class'] ?? null;

        if (!is_string($idRaw) || trim($idRaw) === '') {
            throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver.id' is required for the service driver");
        }

        self::registerServiceKeyResolver($container, trim($idRaw));
    }

    private static function registerCallableKeyResolver(callable $callable, Container $container): void
    {
        $closure = Closure::fromCallable($callable);

        if ($container->isRegistered(CallableKeyResolver::class)) {
            $container->alias(RateLimitKeyResolverInterface::class, CallableKeyResolver::class);

            return;
        }

        $container->singleton(
            CallableKeyResolver::class,
            static fn (): CallableKeyResolver => new CallableKeyResolver($closure),
        );
        $container->alias(RateLimitKeyResolverInterface::class, CallableKeyResolver::class);
    }

    private static function registerServiceKeyResolver(Container $container, string $serviceId): void
    {
        if ($serviceId === RateLimitKeyResolverInterface::class) {
            throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver' must reference a concrete resolver service");
        }

        if (!$container->isRegistered($serviceId) && !class_exists($serviceId)) {
            throw new InvalidRateLimitException(sprintf("Rate limit key resolver service '%s' is not registered", $serviceId));
        }

        $container->singleton(
            RateLimitKeyResolverInterface::class,
            static function (Application $app) use ($serviceId): RateLimitKeyResolverInterface {
                $resolved = ConfigReader::resolveService($app, $serviceId, 'rate_limit.key_resolver');

                if (!$resolved instanceof RateLimitKeyResolverInterface) {
                    throw new InvalidRateLimitException(sprintf(
                        "Rate limit key resolver service '%s' must implement %s",
                        $serviceId,
                        RateLimitKeyResolverInterface::class,
                    ));
                }

                return $resolved;
            },
        );
    }
}
