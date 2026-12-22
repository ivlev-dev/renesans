<?php

declare(strict_types=1);

namespace Renesans\Bindings\Csrf;

use Renesans\Csrf\CsrfException;
use Renesans\Csrf\CsrfMiddleware;
use Renesans\Csrf\CsrfOptions;
use Renesans\Csrf\CsrfTokenManager;
use Closure;
use InvalidArgumentException;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Throwable;

final class CsrfServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        $config = self::readConfig($app);
        $container = $app->getContainer();

        if (!$container->isRegistered(CsrfOptions::class)) {
            $options = $config['options'] ?? null;

            if ($options !== null) {
                if (!$options instanceof CsrfOptions) {
                    throw new CsrfException("Configuration 'csrf.options' must be a " . CsrfOptions::class . ' instance');
                }

                $container->value(CsrfOptions::class, $options);
            } else {
                $container->singleton(CsrfOptions::class, static function (Application $app) use ($config): CsrfOptions {
                    return self::buildOptions($app, $config);
                });
            }
        }

        if (!$container->isRegistered(CsrfTokenManager::class)) {
            $manager = $config['manager'] ?? null;

            if ($manager !== null) {
                if (!$manager instanceof CsrfTokenManager) {
                    throw new CsrfException("Configuration 'csrf.manager' must be a " . CsrfTokenManager::class . ' instance');
                }

                $container->value(CsrfTokenManager::class, $manager);
            } else {
                $container->singleton(CsrfTokenManager::class, static fn (): CsrfTokenManager => new CsrfTokenManager());
            }
        }

        if (!$container->isRegistered(CsrfMiddleware::class)) {
            $middleware = $config['middleware'] ?? null;

            if ($middleware !== null) {
                if (!$middleware instanceof CsrfMiddleware) {
                    throw new CsrfException("Configuration 'csrf.middleware' must be a " . CsrfMiddleware::class . ' instance');
                }

                $container->value(CsrfMiddleware::class, $middleware);
            } else {
                $container->singleton(CsrfMiddleware::class, static function (Application $app) use ($config): CsrfMiddleware {
                    $options = $app->getContainer()->get(CsrfOptions::class);

                    if (!$options instanceof CsrfOptions) {
                        throw new CsrfException('Container service ' . CsrfOptions::class . ' is invalid');
                    }

                    $failureHandler = self::resolveOptionalCallable(
                        $app,
                        $config['failure_handler'] ?? null,
                        "csrf.failure_handler",
                    );

                    return new CsrfMiddleware($options, $failureHandler);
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
        $config = $app->getConfig()->get('csrf');

        if ($config === null) {
            return [];
        }

        if (!is_array($config)) {
            throw new CsrfException("Configuration 'csrf' must be an array");
        }

        return $config;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function buildOptions(Application $app, array $config): CsrfOptions
    {
        $protectedMethods = $config['protected_methods'] ?? ['POST', 'PUT', 'PATCH', 'DELETE'];

        if (!is_array($protectedMethods) || !array_is_list($protectedMethods)) {
            throw new CsrfException("Configuration 'csrf.protected_methods' must be a list of HTTP methods");
        }

        $methods = [];

        foreach ($protectedMethods as $method) {
            if (!is_string($method)) {
                throw new CsrfException("Configuration 'csrf.protected_methods' must contain only strings");
            }

            $methods[] = $method;
        }

        $exceptPaths = $config['except_paths'] ?? [];

        if (!is_array($exceptPaths) || !array_is_list($exceptPaths)) {
            throw new CsrfException("Configuration 'csrf.except_paths' must be a list of path patterns");
        }

        $paths = [];

        foreach ($exceptPaths as $path) {
            if (!is_string($path)) {
                throw new CsrfException("Configuration 'csrf.except_paths' must contain only strings");
            }

            $paths[] = $path;
        }

        $skipWhen = self::resolveOptionalCallable($app, $config['skip_when'] ?? null, 'csrf.skip_when');

        try {
            return new CsrfOptions(
                headerName: self::stringOption($config, 'header_name', 'X-CSRF-Token'),
                fieldName: self::stringOption($config, 'field_name', '_token'),
                protectedMethods: $methods,
                exceptPaths: $paths,
                skipWhen: $skipWhen,
                acceptJsonToken: self::boolOption($config, 'accept_json_token', false),
                failureStatusCode: self::intOption($config, 'failure_status_code', 403),
                failureMessage: self::stringOption($config, 'failure_message', 'Invalid CSRF token'),
            );
        } catch (InvalidArgumentException $error) {
            throw new CsrfException('Invalid CSRF options: ' . $error->getMessage(), 0, $error);
        }
    }

    private static function resolveOptionalCallable(Application $app, mixed $value, string $label): ?Closure
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof Closure) {
            return $value;
        }

        if (is_callable($value)) {
            return Closure::fromCallable($value);
        }

        if (is_string($value) && trim($value) !== '') {
            $serviceId = trim($value);
            $container = $app->getContainer();

            if (!$container->isRegistered($serviceId)) {
                throw new CsrfException(sprintf("Configuration '%s' references unknown callable service '%s'", $label, $serviceId));
            }

            try {
                $resolved = $container->get($serviceId);
            } catch (Throwable $error) {
                throw new CsrfException(sprintf("Unable to resolve %s service '%s': %s", $label, $serviceId, $error->getMessage()), 0, $error);
            }

            if (!is_callable($resolved)) {
                throw new CsrfException(sprintf("%s service '%s' must be callable", ucfirst($label), $serviceId));
            }

            return Closure::fromCallable($resolved);
        }

        throw new CsrfException(sprintf("Configuration '%s' must be callable, a registered callable service id or null", $label));
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function stringOption(array $config, string $key, string $default): string
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        if (!is_string($config[$key])) {
            throw new CsrfException(sprintf("Configuration 'csrf.%s' must be a string", $key));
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

        throw new CsrfException(sprintf("Configuration 'csrf.%s' must be an integer", $key));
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
            throw new CsrfException(sprintf("Configuration 'csrf.%s' must be a boolean", $key));
        }

        return $config[$key];
    }
}
