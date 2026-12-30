<?php

declare(strict_types=1);

namespace Renesans\Bindings\Observability\Internal;

use Renesans\Application\Application;
use Renesans\Observability\Exception\ObservabilityException;
use Renesans\Observability\Security\EndpointAccessMiddleware;
use Renesans\Observability\Security\EndpointAccessOptions;
use Renesans\Observability\Security\EndpointAccessPolicy;
use Throwable;

/**
 * @internal
 */
final class AccessRegistrar
{
    public static function register(Application $app): void
    {
        ContainerHelper::registerSingleton($app, EndpointAccessOptions::class, static function () use ($app): EndpointAccessOptions {
            $config = ConfigReader::config($app);
            $section = self::section($config);

            $public = ConfigReader::boolOption(
                $section,
                'public',
                false,
                "observability.endpoints.public",
            );
            $publicPaths = ConfigReader::stringListOption(
                $section,
                'public_paths',
                [],
                "observability.endpoints.public_paths",
            );
            $protectedPaths = ConfigReader::stringListOption(
                $section,
                'protected_paths',
                EndpointAccessOptions::DEFAULT_PROTECTED_PATHS,
                "observability.endpoints.protected_paths",
            );
            $bearerToken = ConfigReader::optionalStringOption(
                $section,
                'bearer_token',
                "observability.endpoints.bearer_token",
            );

            if ($bearerToken === null && !array_key_exists('bearer_token', $section)) {
                $bearerToken = ConfigReader::optionalStringOption(
                    $section,
                    'token',
                    "observability.endpoints.token",
                );
            }

            $basicUsername = ConfigReader::optionalStringOption(
                $section,
                'basic_username',
                "observability.endpoints.basic_username",
            );
            $basicPassword = ConfigReader::optionalStringOption(
                $section,
                'basic_password',
                "observability.endpoints.basic_password",
            );
            $ipAllowlist = ConfigReader::stringListOption(
                $section,
                'ip_allowlist',
                [],
                "observability.endpoints.ip_allowlist",
            );
            $trustedProxies = ConfigReader::stringListOption(
                $section,
                'trusted_proxies',
                [],
                "observability.endpoints.trusted_proxies",
            );

            try {
                return new EndpointAccessOptions(
                    public: $public,
                    publicPaths: $publicPaths,
                    protectedPaths: $protectedPaths,
                    bearerToken: $bearerToken,
                    basicUsername: $basicUsername,
                    basicPassword: $basicPassword,
                    ipAllowlist: $ipAllowlist,
                    trustedProxies: $trustedProxies,
                );
            } catch (Throwable $error) {
                throw new ObservabilityException(
                    'Invalid observability endpoint access configuration: ' . $error->getMessage(),
                    0,
                    $error,
                );
            }
        });

        ContainerHelper::registerSingleton($app, EndpointAccessPolicy::class, static function () use ($app): EndpointAccessPolicy {
            $options = ContainerHelper::resolve($app, EndpointAccessOptions::class, EndpointAccessOptions::class);

            return new EndpointAccessPolicy($options);
        });

        ContainerHelper::registerSingleton($app, EndpointAccessMiddleware::class, static function () use ($app): EndpointAccessMiddleware {
            $policy = ContainerHelper::resolve($app, EndpointAccessPolicy::class, EndpointAccessPolicy::class);

            return new EndpointAccessMiddleware($policy);
        });
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function section(array $config): array
    {
        if (array_key_exists('endpoints', $config)) {
            return ConfigReader::section($config, 'endpoints');
        }

        if (array_key_exists('access_control', $config)) {
            $control = ConfigReader::section($config, 'access_control');

            if (array_key_exists('endpoints', $control)) {
                return ConfigReader::section($control, 'endpoints');
            }

            return $control;
        }

        return [];
    }
}
