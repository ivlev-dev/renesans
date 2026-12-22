<?php

declare(strict_types=1);

namespace Renesans\Bindings\Session;

use Renesans\Session\FileSessionStore;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\RedisSessionStore;
use Renesans\Session\Session;
use Renesans\Session\SessionException;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionMiddleware;
use Renesans\Session\SessionOptions;
use Renesans\Session\SessionStoreInterface;
use Closure;
use InvalidArgumentException;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Cookie\CookieSigner;
use Renesans\Cookie\SameSite;
use Renesans\DI\Container;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPoolOptions;
use Throwable;

final class SessionServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        $config = self::readConfig($app);
        $container = $app->getContainer();

        if (!$container->isRegistered(SessionStoreInterface::class)) {
            self::registerStore($app, $config);
        }

        if (!$container->isRegistered(SessionOptions::class)) {
            $options = $config['options'] ?? null;

            if ($options !== null) {
                if (!$options instanceof SessionOptions) {
                    throw new SessionException("Configuration 'session.options' must be a " . SessionOptions::class . ' instance');
                }

                $container->value(SessionOptions::class, $options);
            } else {
                $container->singleton(SessionOptions::class, static fn (): SessionOptions => self::buildOptions($config));
            }
        }

        if (!$container->isRegistered(SessionManager::class)) {
            $manager = $config['manager'] ?? null;

            if ($manager !== null) {
                if (!$manager instanceof SessionManager) {
                    throw new SessionException("Configuration 'session.manager' must be a " . SessionManager::class . ' instance');
                }

                $container->value(SessionManager::class, $manager);
            } else {
                $container->singleton(SessionManager::class, static function (Application $app) use ($config): SessionManager {
                    $container = $app->getContainer();
                    $store = $container->get(SessionStoreInterface::class);

                    if (!$store instanceof SessionStoreInterface) {
                        throw new SessionException('Container service ' . SessionStoreInterface::class . ' must implement ' . SessionStoreInterface::class);
                    }

                    $options = $container->get(SessionOptions::class);

                    if (!$options instanceof SessionOptions) {
                        throw new SessionException('Container service ' . SessionOptions::class . ' is invalid');
                    }

                    $clock = self::resolveOptionalClock($app, $config['clock'] ?? null);

                    return new SessionManager($store, $options, $clock);
                });
            }
        }

        if (!$container->isRegistered(SessionMiddleware::class)) {
            $middleware = $config['middleware'] ?? null;

            if ($middleware !== null) {
                if (!$middleware instanceof SessionMiddleware) {
                    throw new SessionException("Configuration 'session.middleware' must be a " . SessionMiddleware::class . ' instance');
                }

                $container->value(SessionMiddleware::class, $middleware);
            } else {
                $container->singleton(SessionMiddleware::class, static function (Application $app): SessionMiddleware {
                    $manager = $app->getContainer()->get(SessionManager::class);

                    if (!$manager instanceof SessionManager) {
                        throw new SessionException('Container service ' . SessionManager::class . ' is invalid');
                    }

                    return new SessionMiddleware($manager);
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
        $config = $app->getConfig()->get('session');

        if ($config === null) {
            return [];
        }

        if (!is_array($config)) {
            throw new SessionException("Configuration 'session' must be an array");
        }

        return $config;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function registerStore(Application $app, array $config): void
    {
        $container = $app->getContainer();
        $store = $config['store'] ?? null;
        $effective = $config;

        if ($store instanceof SessionStoreInterface) {
            $container->value(SessionStoreInterface::class, $store);

            return;
        }

        if (is_string($store)) {
            if (trim($store) === '') {
                throw new SessionException("Configuration 'session.store' must not be empty");
            }

            $driverCandidate = strtolower(trim($store));

            if (in_array($driverCandidate, ['file', 'memory', 'in-memory', 'inmemory', 'redis'], true)) {
                $effective['driver'] = $driverCandidate;
            } else {
                self::registerStoreService($container, $store);

                return;
            }
        } elseif (is_array($store)) {
            $effective = [...$config, ...$store];
        } elseif ($store !== null) {
            throw new SessionException("Configuration 'session.store' must be a string, array or " . SessionStoreInterface::class . ' instance');
        }

        $driver = $effective['driver'] ?? 'file';

        if (!is_string($driver) || trim($driver) === '') {
            throw new SessionException("Configuration 'session.driver' must be a non-empty string");
        }

        $driver = strtolower(trim($driver));

        match ($driver) {
            'file' => self::registerFileStore($app, $container, $effective),
            'memory', 'in-memory', 'inmemory' => self::registerMemoryStore($app, $container, $effective),
            'redis' => self::registerRedisStore($app, $container, $effective),
            default => throw new SessionException(sprintf("Unsupported session driver '%s'", $driver)),
        };
    }

    private static function registerStoreService(Container $container, string $serviceId): void
    {
        if ($serviceId === SessionStoreInterface::class) {
            throw new SessionException("Configuration 'session.store' must reference a concrete store service or driver");
        }

        if (!$container->isRegistered($serviceId) && !class_exists($serviceId)) {
            throw new SessionException(sprintf("Session store service '%s' is not registered", $serviceId));
        }

        $container->singleton(
            SessionStoreInterface::class,
            static function (Application $app) use ($serviceId): SessionStoreInterface {
                $store = $app->getContainer()->get($serviceId);

                if (!$store instanceof SessionStoreInterface) {
                    throw new SessionException(sprintf(
                        "Session store service '%s' must implement %s",
                        $serviceId,
                        SessionStoreInterface::class,
                    ));
                }

                return $store;
            },
        );
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function registerFileStore(Application $app, Container $container, array $config): void
    {
        if ($container->isRegistered(FileSessionStore::class)) {
            $container->alias(SessionStoreInterface::class, FileSessionStore::class);

            return;
        }

        $directoryRaw = $config['directory'] ?? null;

        if ($directoryRaw !== null && (!is_string($directoryRaw) || trim($directoryRaw) === '')) {
            throw new SessionException("Configuration 'session.directory' must be a non-empty string");
        }

        $directory = $directoryRaw;

        $container->singleton(FileSessionStore::class, static function (Application $app) use ($config, $directory): FileSessionStore {
            $path = $directory ?? $app->basePath('storage/sessions');

            if (!str_starts_with($path, '/') && preg_match('~^[A-Za-z]:[\\\\/]~', $path) !== 1) {
                $path = $app->basePath($path);
            }

            $clock = self::resolveOptionalClock($app, $config['clock'] ?? null);

            try {
                return new FileSessionStore($path, $clock);
            } catch (SessionException $error) {
                throw $error;
            } catch (Throwable $error) {
                throw new SessionException('Unable to initialize file session store: ' . $error->getMessage(), 0, $error);
            }
        });
        $container->alias(SessionStoreInterface::class, FileSessionStore::class);
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function registerMemoryStore(Application $app, Container $container, array $config): void
    {
        if ($container->isRegistered(InMemorySessionStore::class)) {
            $container->alias(SessionStoreInterface::class, InMemorySessionStore::class);

            return;
        }

        $container->singleton(InMemorySessionStore::class, static function (Application $app) use ($config): InMemorySessionStore {
            return new InMemorySessionStore(self::resolveOptionalClock($app, $config['clock'] ?? null));
        });
        $container->alias(SessionStoreInterface::class, InMemorySessionStore::class);
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function registerRedisStore(Application $app, Container $container, array $config): void
    {
        if ($container->isRegistered(RedisSessionStore::class)) {
            $container->alias(SessionStoreInterface::class, RedisSessionStore::class);

            return;
        }

        $redisConfigRaw = $config['redis'] ?? null;

        if ($redisConfigRaw === null) {
            $redisConfig = [];
        } elseif (is_array($redisConfigRaw)) {
            $redisConfig = $redisConfigRaw;
        } elseif (is_string($redisConfigRaw) && trim($redisConfigRaw) !== '') {
            $redisConfig = ['connection' => trim($redisConfigRaw)];
        } else {
            throw new SessionException("Configuration 'session.redis' must be an array, connection name or null");
        }

        $prefix = $redisConfig['prefix'] ?? $config['prefix'] ?? 'renesans:session:';

        if (!is_string($prefix) || $prefix === '') {
            throw new SessionException("Configuration 'session.redis.prefix' must be a non-empty string");
        }

        $clientOption = $redisConfig['client'] ?? $config['client'] ?? null;
        $connection = $redisConfig['connection'] ?? $config['connection'] ?? null;

        if (
            $connection !== null
            && !is_array($connection)
            && (!is_string($connection) || trim($connection) === '')
        ) {
            throw new SessionException("Configuration 'session.redis.connection' must be a connection array, non-empty connection name or null");
        }

        if (
            $clientOption !== null
            && !$clientOption instanceof RedisClient
            && !is_string($clientOption)
            && !is_array($clientOption)
        ) {
            throw new SessionException("Configuration 'session.redis.client' must be a service id, connection array or RedisClient instance");
        }

        $container->singleton(
            RedisSessionStore::class,
            static function (Application $app) use ($config, $prefix, $clientOption, $connection): RedisSessionStore {
                [$client, $managed] = self::resolveRedisClient($app, $clientOption, $connection);

                if ($managed) {
                    $app->onShutdown(static function () use ($client): void {
                        $client->close();
                    });
                }

                return new RedisSessionStore(
                    $client,
                    $prefix,
                    self::resolveOptionalClock($app, $config['clock'] ?? null),
                );
            },
        );
        $container->alias(SessionStoreInterface::class, RedisSessionStore::class);
    }

    /**
     * @return array{0: RedisClient, 1: bool}
     */
    private static function resolveRedisClient(Application $app, mixed $clientOption, mixed $connection): array
    {
        if ($clientOption instanceof RedisClient) {
            return [$clientOption, false];
        }

        $container = $app->getContainer();

        if (is_string($clientOption)) {
            $serviceId = trim($clientOption);

            if ($serviceId === '') {
                throw new SessionException("Configuration 'session.redis.client' must not be empty");
            }

            if (!$container->isRegistered($serviceId)) {
                throw new SessionException(sprintf("Session Redis client service '%s' is not registered", $serviceId));
            }

            $client = $container->get($serviceId);

            if (!$client instanceof RedisClient) {
                throw new SessionException(sprintf("Session Redis client service '%s' must be a RedisClient", $serviceId));
            }

            return [$client, false];
        }

        if (is_array($clientOption)) {
            /** @var array<string, mixed> $clientConfig */
            $clientConfig = $clientOption;

            return [self::createRedisClient($app, $clientConfig), true];
        }

        if (is_array($connection)) {
            /** @var array<string, mixed> $connection */
            return [self::createRedisClient($app, $connection), true];
        }

        if ($connection !== null) {
            if (!is_string($connection) || trim($connection) === '') {
                throw new SessionException("Configuration 'session.redis.connection' must be a connection array, non-empty connection name or null");
            }

            $connectionName = trim($connection);
            $connectionConfig = self::resolveRedisConnectionConfig($app, $connectionName);

            return [self::createRedisClient($app, $connectionConfig), true];
        }

        if ($container->isRegistered(RedisClient::class)) {
            $client = $container->get(RedisClient::class);

            if (!$client instanceof RedisClient) {
                throw new SessionException('Container service ' . RedisClient::class . ' must be a RedisClient');
            }

            return [$client, false];
        }

        $rootConfig = $app->getConfig()->get('redis');

        if (
            is_array($rootConfig)
            && (
                array_key_exists('host', $rootConfig)
                || array_key_exists('port', $rootConfig)
                || array_key_exists('password', $rootConfig)
                || array_key_exists('database', $rootConfig)
            )
        ) {
            /** @var array<string, mixed> $rootConfig */
            return [self::createRedisClient($app, $rootConfig), true];
        }

        throw new SessionException(
            "Session Redis store requires a registered RedisClient service, 'session.redis.client' or 'session.redis.connection' configuration",
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function resolveRedisConnectionConfig(Application $app, string $connection): array
    {
        $config = $app->getConfig();

        foreach (['redis.connections.' . $connection, 'redis.' . $connection] as $key) {
            $value = $config->get($key);

            if (is_array($value)) {
                /** @var array<string, mixed> $value */
                return $value;
            }
        }

        throw new SessionException(sprintf("Redis connection '%s' is not configured", $connection));
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function createRedisClient(Application $app, array $config): RedisClient
    {
        try {
            $options = RedisOptions::fromArray($config);
            $poolOptions = null;

            if (array_key_exists('pool', $config)) {
                if (!is_array($config['pool'])) {
                    throw new SessionException('Redis pool configuration must be an array');
                }

                /** @var array<string, mixed> $poolConfig */
                $poolConfig = $config['pool'];
                $poolOptions = self::createRedisPoolOptions($poolConfig);
            }

            return new RedisClient($options, $poolOptions, $app->getLoop());
        } catch (SessionException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new SessionException('Invalid Redis configuration: ' . $error->getMessage(), 0, $error);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function createRedisPoolOptions(array $config): RedisPoolOptions
    {
        return new RedisPoolOptions(
            maxConnections: self::intPoolOption($config, 'max_connections', 10),
            minConnections: self::intPoolOption($config, 'min_connections', 0),
            maxIdle: self::intPoolOption($config, 'max_idle', 10),
            idleTimeout: self::floatPoolOption($config, 'idle_timeout', 60.0),
            acquireTimeout: self::floatPoolOption($config, 'acquire_timeout', 5.0),
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function intPoolOption(array $config, string $key, int $default): int
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            throw new SessionException(sprintf('Redis pool option "%s" must be an integer', $key));
        }

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function floatPoolOption(array $config, string $key, float $default): float
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value) && !is_float($value) && !is_string($value)) {
            throw new SessionException(sprintf('Redis pool option "%s" must be numeric', $key));
        }

        return (float) $value;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function buildOptions(array $config): SessionOptions
    {
        $sameSiteRaw = $config['same_site'] ?? SameSite::Lax;

        if ($sameSiteRaw instanceof SameSite) {
            $sameSite = $sameSiteRaw;
        } elseif (is_string($sameSiteRaw)) {
            $sameSite = match (strtolower(trim($sameSiteRaw))) {
                'lax' => SameSite::Lax,
                'strict' => SameSite::Strict,
                'none' => SameSite::None,
                default => throw new SessionException("Configuration 'session.same_site' must be one of lax, strict or none"),
            };
        } else {
            throw new SessionException("Configuration 'session.same_site' must be a SameSite instance or string");
        }

        $domainRaw = $config['domain'] ?? null;

        if ($domainRaw === null) {
            $domain = null;
        } elseif (is_string($domainRaw)) {
            $domain = $domainRaw === '' ? null : $domainRaw;
        } else {
            throw new SessionException("Configuration 'session.domain' must be a string or null");
        }

        $signerRaw = $config['signer'] ?? null;

        if ($signerRaw === null) {
            $signer = null;
        } elseif ($signerRaw instanceof CookieSigner) {
            $signer = $signerRaw;
        } elseif (is_string($signerRaw)) {
            try {
                $signer = new CookieSigner($signerRaw);
            } catch (InvalidArgumentException $error) {
                throw new SessionException("Configuration 'session.signer' is invalid: " . $error->getMessage(), 0, $error);
            }
        } elseif (is_array($signerRaw)) {
            $secrets = [];

            foreach ($signerRaw as $secret) {
                if (!is_string($secret)) {
                    throw new SessionException("Configuration 'session.signer' must contain only string secrets");
                }

                $secrets[] = $secret;
            }

            try {
                $signer = new CookieSigner($secrets);
            } catch (InvalidArgumentException $error) {
                throw new SessionException("Configuration 'session.signer' is invalid: " . $error->getMessage(), 0, $error);
            }
        } else {
            throw new SessionException("Configuration 'session.signer' must be a CookieSigner instance, secret string, list of secrets or null");
        }

        $pathKey = array_key_exists('cookie_path', $config) ? 'cookie_path' : 'path';

        try {
            return new SessionOptions(
                cookieName: self::stringOption($config, 'cookie_name', 'renesans_session'),
                cookieLifetime: self::intOption($config, 'cookie_lifetime', 0),
                idleTimeout: self::intOption($config, 'idle_timeout', 1800),
                absoluteTimeout: self::intOption($config, 'absolute_timeout', 86400),
                secure: self::boolOption($config, 'secure', true),
                httpOnly: self::boolOption($config, 'http_only', true),
                sameSite: $sameSite,
                path: self::stringOption($config, $pathKey, '/'),
                domain: $domain,
                partitioned: self::boolOption($config, 'partitioned', false),
                signer: $signer,
                gcProbability: self::intOption($config, 'gc_probability', 2),
                idBytes: self::intOption($config, 'id_bytes', 32),
            );
        } catch (InvalidArgumentException $error) {
            throw new SessionException('Invalid session options: ' . $error->getMessage(), 0, $error);
        }
    }

    private static function resolveOptionalClock(Application $app, mixed $value): ?Closure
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
            $container = $app->getContainer();

            if ($container->isRegistered($value) || class_exists($value)) {
                $clock = $container->get($value);

                if (is_callable($clock)) {
                    return Closure::fromCallable($clock);
                }

                throw new SessionException(sprintf("Session clock service '%s' must be callable", $value));
            }
        }

        throw new SessionException("Configuration 'session.clock' must be callable or null");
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
            throw new SessionException(sprintf("Configuration 'session.%s' must be a string", $key));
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

        throw new SessionException(sprintf("Configuration 'session.%s' must be an integer", $key));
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
            throw new SessionException(sprintf("Configuration 'session.%s' must be a boolean", $key));
        }

        return $config[$key];
    }
}
