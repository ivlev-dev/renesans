<?php

declare(strict_types=1);

namespace Renesans\Bindings\Security;

use Renesans\Security\ClientIpResolver;
use Renesans\Security\ContentSecurityPolicy;
use Renesans\Security\CrossOriginEmbedderPolicy;
use Renesans\Security\CrossOriginOpenerPolicy;
use Renesans\Security\CrossOriginResourcePolicy;
use Renesans\Security\CspBuilder;
use Renesans\Security\FrameOption;
use Renesans\Security\PermissionsPolicy;
use Renesans\Security\ReferrerPolicy;
use Renesans\Security\SecurityException;
use Renesans\Security\SecurityHeadersMiddleware;
use Renesans\Security\SecurityHeadersOptions;
use Renesans\Security\TrustedProxies;
use Renesans\Security\XssProtection;
use Renesans\RateLimit\ClientIpRateLimitKeyResolver;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Throwable;

final class SecurityServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        $config = self::readConfig($app);
        $container = $app->getContainer();

        if (!$container->isRegistered(TrustedProxies::class)) {
            $trustedProxies = $config['trusted_proxies'] ?? null;

            if ($trustedProxies instanceof TrustedProxies) {
                $container->value(TrustedProxies::class, $trustedProxies);
            } else {
                $container->singleton(TrustedProxies::class, static function (Application $app) use ($config): TrustedProxies {
                    return self::buildTrustedProxies($app, $config);
                });
            }
        }

        if (!$container->isRegistered(ClientIpResolver::class)) {
            $resolver = $config['client_ip_resolver'] ?? null;

            if ($resolver !== null) {
                if (!$resolver instanceof ClientIpResolver) {
                    throw new SecurityException("Configuration 'security.client_ip_resolver' must be a " . ClientIpResolver::class . ' instance');
                }

                $container->value(ClientIpResolver::class, $resolver);
            } else {
                $container->singleton(ClientIpResolver::class, static function (Application $app): ClientIpResolver {
                    $trustedProxies = $app->getContainer()->get(TrustedProxies::class);

                    if (!$trustedProxies instanceof TrustedProxies) {
                        throw new SecurityException('Container service ' . TrustedProxies::class . ' is invalid');
                    }

                    return new ClientIpResolver($trustedProxies);
                });
            }
        }

        if (!$container->isRegistered(SecurityHeadersOptions::class)) {
            $options = $config['options'] ?? null;

            if ($options !== null) {
                if (!$options instanceof SecurityHeadersOptions) {
                    throw new SecurityException("Configuration 'security.options' must be a " . SecurityHeadersOptions::class . ' instance');
                }

                $container->value(SecurityHeadersOptions::class, $options);
            } else {
                $container->singleton(SecurityHeadersOptions::class, static fn (): SecurityHeadersOptions => self::buildOptions($config));
            }
        }

        if (!$container->isRegistered(SecurityHeadersMiddleware::class)) {
            $middleware = $config['middleware'] ?? null;

            if ($middleware !== null) {
                if (!$middleware instanceof SecurityHeadersMiddleware) {
                    throw new SecurityException("Configuration 'security.middleware' must be a " . SecurityHeadersMiddleware::class . ' instance');
                }

                $container->value(SecurityHeadersMiddleware::class, $middleware);
            } else {
                $container->singleton(SecurityHeadersMiddleware::class, static function (Application $app): SecurityHeadersMiddleware {
                    $container = $app->getContainer();
                    $options = $container->get(SecurityHeadersOptions::class);

                    if (!$options instanceof SecurityHeadersOptions) {
                        throw new SecurityException('Container service ' . SecurityHeadersOptions::class . ' is invalid');
                    }

                    $resolver = $container->get(ClientIpResolver::class);

                    if (!$resolver instanceof ClientIpResolver) {
                        throw new SecurityException('Container service ' . ClientIpResolver::class . ' is invalid');
                    }

                    return new SecurityHeadersMiddleware($options, $resolver);
                });
            }
        }

        if (!$container->isRegistered(ClientIpRateLimitKeyResolver::class)) {
            $keyResolver = $config['rate_limit_key_resolver'] ?? null;

            if ($keyResolver !== null) {
                if (!$keyResolver instanceof ClientIpRateLimitKeyResolver) {
                    throw new SecurityException("Configuration 'security.rate_limit_key_resolver' must be a " . ClientIpRateLimitKeyResolver::class . ' instance');
                }

                $container->value(ClientIpRateLimitKeyResolver::class, $keyResolver);
            } else {
                $container->singleton(ClientIpRateLimitKeyResolver::class, static function (Application $app): ClientIpRateLimitKeyResolver {
                    $resolver = $app->getContainer()->get(ClientIpResolver::class);

                    if (!$resolver instanceof ClientIpResolver) {
                        throw new SecurityException('Container service ' . ClientIpResolver::class . ' is invalid');
                    }

                    return new ClientIpRateLimitKeyResolver($resolver);
                });
            }
        }
    }

    public function boot(Application $app): void
    {
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function readConfig(Application $app): array
    {
        $config = $app->getConfig()->get('security');

        if ($config === null) {
            return [];
        }

        if (!is_array($config)) {
            throw new SecurityException("Configuration 'security' must be an array");
        }

        return $config;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function buildTrustedProxies(Application $app, array $config): TrustedProxies
    {
        $proxies = self::trustedProxiesConfig($app, $config);

        if (array_key_exists('excluded_proxies', $config)) {
            $excluded = $config['excluded_proxies'];
        } elseif (array_key_exists('trusted_proxies_excluded', $config)) {
            $excluded = $config['trusted_proxies_excluded'];
        } else {
            $excluded = [];
        }

        if ($excluded === null) {
            $excluded = [];
        }

        if (!is_array($excluded)) {
            throw new SecurityException("Configuration 'security.excluded_proxies' must be an array");
        }

        try {
            return new TrustedProxies($proxies, $excluded);
        } catch (SecurityException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new SecurityException('Invalid trusted proxy configuration: ' . $error->getMessage(), 0, $error);
        }
    }

    /**
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    private static function trustedProxiesConfig(Application $app, array $config): array
    {
        if (array_key_exists('trusted_proxies', $config)) {
            $proxies = $config['trusted_proxies'];
        } else {
            $configRepository = $app->getConfig();
            $proxies = $configRepository->get('rate_limit.trusted_proxies');

            if ($proxies === null) {
                $proxies = $configRepository->get('rate_limits.trusted_proxies');
            }

            if ($proxies === null) {
                $proxies = $configRepository->get('auth.rate_limits.trusted_proxies');
            }
        }

        if ($proxies === null) {
            return [];
        }

        if (!is_array($proxies)) {
            throw new SecurityException("Configuration 'security.trusted_proxies' must be an array");
        }

        return $proxies;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function buildOptions(array $config): SecurityHeadersOptions
    {
        try {
            return new SecurityHeadersOptions(
                csp: self::cspOption($config),
                hsts: self::boolOption($config, 'hsts', true),
                hstsMaxAge: self::intOption($config, 'hsts_max_age', 31536000),
                hstsIncludeSubDomains: self::boolOption($config, 'hsts_include_subdomains', true),
                hstsPreload: self::boolOption($config, 'hsts_preload', false),
                hstsAlways: self::boolOption($config, 'hsts_always', false),
                xContentTypeOptions: self::boolOption($config, 'x_content_type_options', true),
                frameOptions: self::frameOptions($config),
                referrerPolicy: self::referrerPolicy($config),
                permissionsPolicy: self::permissionsPolicy($config),
                crossOriginOpenerPolicy: self::crossOriginOpenerPolicy($config),
                crossOriginEmbedderPolicy: self::crossOriginEmbedderPolicy($config),
                crossOriginResourcePolicy: self::crossOriginResourcePolicy($config),
                xssProtection: self::xssProtection($config),
                removeServerHeader: self::boolOption($config, 'remove_server_header', true),
                removePoweredBy: self::boolOption($config, 'remove_powered_by', true),
                customHeaders: self::customHeaders($config),
                cspNonceDirectives: self::cspNonceDirectives($config),
                overrideExisting: self::boolOption($config, 'override_existing', false),
            );
        } catch (SecurityException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new SecurityException('Invalid security headers options: ' . $error->getMessage(), 0, $error);
        }
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function cspOption(array $config): ContentSecurityPolicy|string|null
    {
        if (!array_key_exists('csp', $config)) {
            return null;
        }

        $value = $config['csp'];

        if ($value === null || $value === false) {
            return null;
        }

        if ($value === true) {
            return CspBuilder::strict();
        }

        if ($value instanceof ContentSecurityPolicy) {
            return $value;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed === '') {
                throw new SecurityException("Configuration 'security.csp' must not be empty");
            }

            return match (strtolower($trimmed)) {
                'strict' => CspBuilder::strict(),
                'default' => CspBuilder::default(),
                default => $value,
            };
        }

        if (is_array($value)) {
            return new ContentSecurityPolicy(self::directivesOption($value, 'security.csp'));
        }

        throw new SecurityException("Configuration 'security.csp' must be a ContentSecurityPolicy, directive array, header string, 'strict', 'default', bool or null");
    }

    /**
     * @return array<string, string|list<string>|bool>
     */
    private static function directivesOption(mixed $value, string $label): array
    {
        if (!is_array($value)) {
            throw new SecurityException(sprintf("Configuration '%s' must be an array of directives", $label));
        }

        $directives = [];

        foreach ($value as $name => $raw) {
            if (!is_string($name) || trim($name) === '') {
                throw new SecurityException(sprintf("Configuration '%s' directive names must be non-empty strings", $label));
            }

            if (is_bool($raw)) {
                $directives[$name] = $raw;
                continue;
            }

            if (is_string($raw)) {
                $directives[$name] = $raw;
                continue;
            }

            if (is_array($raw) && array_is_list($raw)) {
                $list = [];

                foreach ($raw as $item) {
                    if (!is_string($item)) {
                        throw new SecurityException(sprintf("Configuration '%s.%s' must contain only string values", $label, $name));
                    }

                    $list[] = $item;
                }

                $directives[$name] = $list;
                continue;
            }

            throw new SecurityException(sprintf("Configuration '%s.%s' must be a string, list of strings or boolean", $label, $name));
        }

        return $directives;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function frameOptions(array $config): FrameOption|string|null
    {
        if (!array_key_exists('frame_options', $config)) {
            return FrameOption::Deny;
        }

        $value = $config['frame_options'];

        if ($value === null || $value === false) {
            return null;
        }

        if ($value instanceof FrameOption || is_string($value)) {
            return $value;
        }

        throw new SecurityException("Configuration 'security.frame_options' must be a FrameOption, string, false or null");
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function referrerPolicy(array $config): ReferrerPolicy|string|null
    {
        if (!array_key_exists('referrer_policy', $config)) {
            return ReferrerPolicy::StrictOriginWhenCrossOrigin;
        }

        $value = $config['referrer_policy'];

        if ($value === null || $value === false) {
            return null;
        }

        if ($value instanceof ReferrerPolicy || is_string($value)) {
            return $value;
        }

        throw new SecurityException("Configuration 'security.referrer_policy' must be a ReferrerPolicy, string, false or null");
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function permissionsPolicy(array $config): PermissionsPolicy|string|null
    {
        if (!array_key_exists('permissions_policy', $config)) {
            return null;
        }

        $value = $config['permissions_policy'];

        if ($value === null || $value === false) {
            return null;
        }

        if ($value instanceof PermissionsPolicy || is_string($value)) {
            return $value;
        }

        if (is_array($value)) {
            $features = [];

            foreach ($value as $feature => $allowlist) {
                if (!is_string($feature) || trim($feature) === '') {
                    throw new SecurityException("Configuration 'security.permissions_policy' feature names must be non-empty strings");
                }

                if (is_string($allowlist)) {
                    $features[$feature] = $allowlist;
                    continue;
                }

                if (is_array($allowlist) && array_is_list($allowlist)) {
                    $list = [];

                    foreach ($allowlist as $origin) {
                        if (!is_string($origin)) {
                            throw new SecurityException("Configuration 'security.permissions_policy' allowlists must contain only strings");
                        }

                        $list[] = $origin;
                    }

                    $features[$feature] = $list;
                    continue;
                }

                throw new SecurityException(sprintf(
                    "Configuration 'security.permissions_policy.%s' must be a string or list of strings",
                    $feature,
                ));
            }

            return new PermissionsPolicy($features);
        }

        throw new SecurityException("Configuration 'security.permissions_policy' must be a PermissionsPolicy, feature array, header string, false or null");
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function crossOriginOpenerPolicy(array $config): CrossOriginOpenerPolicy|string|null
    {
        if (!array_key_exists('cross_origin_opener_policy', $config)) {
            return CrossOriginOpenerPolicy::SameOrigin;
        }

        $value = $config['cross_origin_opener_policy'];

        if ($value === null || $value === false) {
            return null;
        }

        if ($value instanceof CrossOriginOpenerPolicy || is_string($value)) {
            return $value;
        }

        throw new SecurityException("Configuration 'security.cross_origin_opener_policy' must be a CrossOriginOpenerPolicy, string, false or null");
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function crossOriginEmbedderPolicy(array $config): CrossOriginEmbedderPolicy|string|null
    {
        if (!array_key_exists('cross_origin_embedder_policy', $config)) {
            return null;
        }

        $value = $config['cross_origin_embedder_policy'];

        if ($value === null || $value === false) {
            return null;
        }

        if ($value instanceof CrossOriginEmbedderPolicy || is_string($value)) {
            return $value;
        }

        throw new SecurityException("Configuration 'security.cross_origin_embedder_policy' must be a CrossOriginEmbedderPolicy, string, false or null");
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function crossOriginResourcePolicy(array $config): CrossOriginResourcePolicy|string|null
    {
        if (!array_key_exists('cross_origin_resource_policy', $config)) {
            return CrossOriginResourcePolicy::SameOrigin;
        }

        $value = $config['cross_origin_resource_policy'];

        if ($value === null || $value === false) {
            return null;
        }

        if ($value instanceof CrossOriginResourcePolicy || is_string($value)) {
            return $value;
        }

        throw new SecurityException("Configuration 'security.cross_origin_resource_policy' must be a CrossOriginResourcePolicy, string, false or null");
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function xssProtection(array $config): XssProtection|string|false|null
    {
        if (!array_key_exists('xss_protection', $config)) {
            return XssProtection::Disabled;
        }

        $value = $config['xss_protection'];

        if ($value === null || $value === false) {
            return $value;
        }

        if ($value instanceof XssProtection || is_string($value)) {
            return $value;
        }

        throw new SecurityException("Configuration 'security.xss_protection' must be an XssProtection, string, false or null");
    }

    /**
     * @param array<array-key, mixed> $config
     * @return array<string, string|list<string>>
     */
    private static function customHeaders(array $config): array
    {
        if (!array_key_exists('custom_headers', $config)) {
            return [];
        }

        $value = $config['custom_headers'];

        if (!is_array($value)) {
            throw new SecurityException("Configuration 'security.custom_headers' must be an array");
        }

        $headers = [];

        foreach ($value as $name => $headerValue) {
            if (!is_string($name) || trim($name) === '') {
                throw new SecurityException("Configuration 'security.custom_headers' names must be non-empty strings");
            }

            if (is_string($headerValue)) {
                $headers[$name] = $headerValue;
                continue;
            }

            if (is_array($headerValue) && array_is_list($headerValue)) {
                $list = [];

                foreach ($headerValue as $item) {
                    if (!is_string($item)) {
                        throw new SecurityException(sprintf("Configuration 'security.custom_headers.%s' must contain only strings", $name));
                    }

                    $list[] = $item;
                }

                $headers[$name] = $list;
                continue;
            }

            throw new SecurityException(sprintf("Configuration 'security.custom_headers.%s' must be a string or list of strings", $name));
        }

        return $headers;
    }

    /**
     * @param array<array-key, mixed> $config
     * @return list<string>
     */
    private static function cspNonceDirectives(array $config): array
    {
        if (!array_key_exists('csp_nonce_directives', $config)) {
            return [];
        }

        $value = $config['csp_nonce_directives'];

        if (!is_array($value) || !array_is_list($value)) {
            throw new SecurityException("Configuration 'security.csp_nonce_directives' must be a list of directive names");
        }

        $directives = [];

        foreach ($value as $directive) {
            if (!is_string($directive)) {
                throw new SecurityException("Configuration 'security.csp_nonce_directives' must contain only strings");
            }

            $directives[] = $directive;
        }

        return $directives;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function boolOption(array $config, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        if (!is_bool($config[$key])) {
            throw new SecurityException(sprintf("Configuration 'security.%s' must be a boolean", $key));
        }

        return $config[$key];
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function intOption(array $config, string $key, int $default): int
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new SecurityException(sprintf("Configuration 'security.%s' must be an integer", $key));
    }
}
