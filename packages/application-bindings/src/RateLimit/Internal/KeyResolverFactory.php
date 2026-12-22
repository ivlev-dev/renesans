<?php

declare(strict_types=1);

namespace Renesans\Bindings\RateLimit\Internal;

use Closure;
use Renesans\Application\Application;
use Renesans\RateLimit\CallableKeyResolver;
use Renesans\RateLimit\ClientIpKeyResolver;
use Renesans\RateLimit\InvalidRateLimitException;
use Renesans\RateLimit\RateLimitKeyResolverInterface;
use Renesans\RateLimit\UserOrIpKeyResolver;

/**
 * @internal
 */
final class KeyResolverFactory
{
    /**
     * @param array<array-key, mixed> $rootConfig
     * @param array<array-key, mixed> $resolverConfig
     * @return array<array-key, mixed>
     */
    public static function trustedProxiesConfig(array $rootConfig, array $resolverConfig): array
    {
        $proxies = array_key_exists('trusted_proxies', $resolverConfig)
            ? $resolverConfig['trusted_proxies']
            : ($rootConfig['trusted_proxies'] ?? []);

        if ($proxies === null) {
            return [];
        }

        if (!is_array($proxies)) {
            throw new InvalidRateLimitException("Configuration 'rate_limit.trusted_proxies' must be an array of IP addresses or CIDR ranges");
        }

        return $proxies;
    }

    /**
     * @param array<array-key, mixed> $rootConfig
     */
    public static function buildUserOrIpResolver(
        Application $app,
        array $rootConfig,
        mixed $userIdResolverRaw,
        mixed $fallbackRaw,
    ): UserOrIpKeyResolver {
        $userIdResolver = $userIdResolverRaw !== null
            ? ConfigReader::resolveCallable($app, $userIdResolverRaw, 'rate_limit.key_resolver.user_id_resolver')
            : null;

        if ($fallbackRaw === null) {
            $fallback = new ClientIpKeyResolver(self::trustedProxiesConfig($rootConfig, []));
        } else {
            $fallback = self::buildKeyResolver($app, $fallbackRaw, $rootConfig);
        }

        return new UserOrIpKeyResolver($userIdResolver, $fallback);
    }

    /**
     * @param array<array-key, mixed> $rootConfig
     */
    public static function buildKeyResolver(Application $app, mixed $raw, array $rootConfig): RateLimitKeyResolverInterface
    {
        if ($raw instanceof RateLimitKeyResolverInterface) {
            return $raw;
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);

            if ($trimmed === '') {
                throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver' must not be empty");
            }

            $driver = strtolower($trimmed);

            if (in_array($driver, ['client_ip', 'client-ip', 'clientip'], true)) {
                return new ClientIpKeyResolver(self::trustedProxiesConfig($rootConfig, []));
            }

            if (in_array($driver, ['user_or_ip', 'user-or-ip'], true)) {
                return self::buildUserOrIpResolver($app, $rootConfig, null, null);
            }

            $resolved = ConfigReader::resolveService($app, $trimmed, 'rate_limit.key_resolver');

            if (!$resolved instanceof RateLimitKeyResolverInterface) {
                throw new InvalidRateLimitException(sprintf(
                    "Rate limit key resolver service '%s' must implement %s",
                    $trimmed,
                    RateLimitKeyResolverInterface::class,
                ));
            }

            return $resolved;
        }

        if ($raw instanceof Closure || is_callable($raw)) {
            return new CallableKeyResolver(ConfigReader::resolveCallable($app, $raw, 'rate_limit.key_resolver'));
        }

        if (is_array($raw)) {
            if (is_callable($raw)) {
                return new CallableKeyResolver(ConfigReader::resolveCallable($app, $raw, 'rate_limit.key_resolver'));
            }

            $driverRaw = $raw['driver'] ?? null;

            if (!is_string($driverRaw) || trim($driverRaw) === '') {
                throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver.driver' must be a non-empty string");
            }

            $driver = strtolower(trim($driverRaw));

            return match ($driver) {
                'client_ip', 'client-ip', 'clientip' => new ClientIpKeyResolver(self::trustedProxiesConfig($rootConfig, $raw)),
                'user_or_ip', 'user-or-ip' => self::buildUserOrIpResolver(
                    $app,
                    $rootConfig,
                    $raw['user_id_resolver'] ?? null,
                    $raw['fallback'] ?? null,
                ),
                'callable' => new CallableKeyResolver(ConfigReader::resolveCallable(
                    $app,
                    $raw['resolver'] ?? throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver.resolver' is required for the callable driver"),
                    'rate_limit.key_resolver.resolver',
                )),
                'service', 'container' => self::resolveKeyResolverService(
                    $app,
                    $raw['id'] ?? $raw['service'] ?? $raw['class'] ?? null,
                ),
                default => throw new InvalidRateLimitException(sprintf("Unsupported rate limit key resolver driver '%s'", $driver)),
            };
        }

        throw new InvalidRateLimitException(
            "Configuration 'rate_limit.key_resolver' must be a driver string, configuration array, callable or " . RateLimitKeyResolverInterface::class . ' instance',
        );
    }

    private static function resolveKeyResolverService(Application $app, mixed $idRaw): RateLimitKeyResolverInterface
    {
        if (!is_string($idRaw) || trim($idRaw) === '') {
            throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver.id' is required for the service driver");
        }

        $resolved = ConfigReader::resolveService($app, trim($idRaw), 'rate_limit.key_resolver');

        if (!$resolved instanceof RateLimitKeyResolverInterface) {
            throw new InvalidRateLimitException(sprintf(
                "Rate limit key resolver service '%s' must implement %s",
                $idRaw,
                RateLimitKeyResolverInterface::class,
            ));
        }

        return $resolved;
    }
}
