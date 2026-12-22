<?php

declare(strict_types=1);

namespace Renesans\Bindings\Scheduler;

use Renesans\Scheduler\CronExpression;
use Renesans\Scheduler\InMemorySchedulerStore;
use Renesans\Scheduler\JobInterface;
use Renesans\Scheduler\RedisSchedulerStore;
use Renesans\Scheduler\Scheduler;
use Renesans\Scheduler\SchedulerStoreInterface;
use Psr\Log\LoggerInterface;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Redis\RedisClient;
use Renesans\Bindings\Scheduler\Command\ScheduleListCommand;
use Renesans\Bindings\Scheduler\Command\ScheduleRunCommand;
use Renesans\Bindings\Scheduler\Command\ScheduleWorkCommand;
use Renesans\Scheduler\Exception\InvalidSchedulerException;
use Throwable;

final class SchedulerServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        $config = $app->getConfig();
        $schedulerConfig = $config->get('scheduler');

        if ($schedulerConfig === null) {
            $schedulerConfig = [];
        }

        if (!is_array($schedulerConfig)) {
            throw new InvalidSchedulerException("Configuration 'scheduler' must be an array");
        }

        /** @var array<string, mixed> $schedulerConfig */
        $timezone = $schedulerConfig['timezone'] ?? 'UTC';

        if (!is_string($timezone) || trim($timezone) === '') {
            throw new InvalidSchedulerException("Configuration 'scheduler.timezone' must be a non-empty string");
        }

        try {
            new \DateTimeZone($timezone);
        } catch (Throwable $error) {
            throw new InvalidSchedulerException(sprintf("Invalid scheduler timezone '%s'", $timezone), 0, $error);
        }

        self::validateStoreConfig($schedulerConfig);

        $tasksConfig = $schedulerConfig['tasks'] ?? [];

        if ($tasksConfig instanceof \Closure || (is_callable($tasksConfig) && !is_array($tasksConfig))) {
            try {
                $tasksConfig = $tasksConfig($app);
            } catch (Throwable $error) {
                throw new InvalidSchedulerException('Unable to resolve scheduler tasks factory: ' . $error->getMessage(), 0, $error);
            }
        }

        if (!is_array($tasksConfig)) {
            throw new InvalidSchedulerException("Configuration 'scheduler.tasks' must be an array or callable returning an array");
        }

        $definitions = self::normalizeTasks($app, $tasksConfig, $timezone);
        $container = $app->getContainer();

        $container->singleton(Scheduler::class, static function (Application $app) use ($definitions, $schedulerConfig, $timezone): Scheduler {
            $logger = self::resolveLogger($app);
            $store = self::buildStore($app, $schedulerConfig);
            $scheduler = new Scheduler($store, $app->getLoop(), $logger, null, $timezone);

            foreach ($definitions as $definition) {
                $scheduler->add(
                    $definition['name'],
                    $definition['expression'],
                    $definition['handler'],
                    $definition['timezone'],
                    $definition['withoutOverlapping'],
                    $definition['lockTtlSeconds'],
                );
            }

            return $scheduler;
        });

        self::registerConsoleCommands($app, [
            ScheduleRunCommand::class,
            ScheduleWorkCommand::class,
            ScheduleListCommand::class,
        ]);
    }

    public function boot(Application $app): void
    {
    }

    /**
     * @param array<string, mixed> $schedulerConfig
     */
    private static function validateStoreConfig(array $schedulerConfig): void
    {
        $store = $schedulerConfig['store'] ?? 'memory';

        if ($store instanceof SchedulerStoreInterface) {
            return;
        }

        if (is_string($store)) {
            $driver = strtolower(trim($store));

            if ($driver === 'memory' || $driver === 'redis') {
                if ($driver === 'redis') {
                    $prefix = $schedulerConfig['prefix'] ?? 'renesans:scheduler:';

                    if (!is_string($prefix) || trim($prefix) === '') {
                        throw new InvalidSchedulerException("Configuration 'scheduler.prefix' must be a non-empty string");
                    }
                }

                return;
            }

            throw new InvalidSchedulerException(sprintf("Unsupported scheduler store '%s'", $store));
        }

        if (!is_array($store)) {
            throw new InvalidSchedulerException("Configuration 'scheduler.store' must be a string, array or SchedulerStoreInterface");
        }

        $driver = strtolower((string) ($store['driver'] ?? 'memory'));

        if ($driver !== 'memory' && $driver !== 'redis') {
            throw new InvalidSchedulerException(sprintf("Unsupported scheduler store driver '%s'", $driver));
        }

        if (array_key_exists('prefix', $store) && (!is_string($store['prefix']) || trim($store['prefix']) === '')) {
            throw new InvalidSchedulerException("Configuration 'scheduler.store.prefix' must be a non-empty string");
        }
    }

    /**
     * @param array<int|string, mixed> $tasksConfig
     * @return list<array{
     *     name: string,
     *     expression: CronExpression,
     *     handler: callable|JobInterface,
     *     timezone: ?string,
     *     withoutOverlapping: bool,
     *     lockTtlSeconds: int
     * }>
     */
    private static function normalizeTasks(Application $app, array $tasksConfig, string $defaultTimezone): array
    {
        $definitions = [];
        $names = [];

        foreach ($tasksConfig as $index => $entry) {
            if (!is_array($entry)) {
                throw new InvalidSchedulerException(sprintf("Configuration 'scheduler.tasks.%s' must be an array", (string) $index));
            }

            $name = $entry['name'] ?? null;

            if (!is_string($name) || trim($name) === '') {
                throw new InvalidSchedulerException(sprintf("Scheduler task at index %s requires a non-empty name", (string) $index));
            }

            $name = trim($name);

            if (isset($names[$name])) {
                throw new InvalidSchedulerException(sprintf("Scheduler task '%s' is already registered", $name));
            }

            $names[$name] = true;
            $expressionRaw = $entry['expression'] ?? $entry['cron'] ?? null;

            if ($expressionRaw instanceof CronExpression) {
                $timezone = $entry['timezone'] ?? null;

                if ($timezone !== null) {
                    if (!is_string($timezone) || trim($timezone) === '') {
                        throw new InvalidSchedulerException(sprintf("Scheduler task '%s' timezone must be a non-empty string or null", $name));
                    }

                    try {
                        new \DateTimeZone($timezone);
                    } catch (Throwable $error) {
                        throw new InvalidSchedulerException(sprintf("Invalid timezone '%s' for scheduler task '%s'", $timezone, $name), 0, $error);
                    }
                }

                $expression = $expressionRaw;
            } else {
                if (!is_string($expressionRaw) || trim($expressionRaw) === '') {
                    throw new InvalidSchedulerException(sprintf("Scheduler task '%s' requires a cron expression", $name));
                }

                $timezone = $entry['timezone'] ?? null;

                if ($timezone !== null && (!is_string($timezone) || trim($timezone) === '')) {
                    throw new InvalidSchedulerException(sprintf("Scheduler task '%s' timezone must be a non-empty string or null", $name));
                }

                if (is_string($timezone)) {
                    try {
                        new \DateTimeZone($timezone);
                    } catch (Throwable $error) {
                        throw new InvalidSchedulerException(sprintf("Invalid timezone '%s' for scheduler task '%s'", $timezone, $name), 0, $error);
                    }
                }

                try {
                    $expression = new CronExpression($expressionRaw, $timezone ?? $defaultTimezone);
                } catch (Throwable $error) {
                    throw new InvalidSchedulerException(sprintf("Invalid cron expression for scheduler task '%s': %s", $name, $error->getMessage()), 0, $error);
                }
            }

            if (!array_key_exists('handler', $entry)) {
                throw new InvalidSchedulerException(sprintf("Scheduler task '%s' requires a handler", $name));
            }

            $handler = self::normalizeHandler($app, $entry['handler'], $name);

            $withoutOverlapping = $entry['without_overlapping'] ?? $entry['withoutOverlapping'] ?? false;

            if (!is_bool($withoutOverlapping)) {
                throw new InvalidSchedulerException(sprintf("Scheduler task '%s' without_overlapping option must be a boolean", $name));
            }

            $lockTtlSeconds = $entry['lock_ttl_seconds'] ?? $entry['lockTtlSeconds'] ?? 300;

            if (!is_int($lockTtlSeconds) || $lockTtlSeconds < 1) {
                throw new InvalidSchedulerException(sprintf("Scheduler task '%s' lock_ttl_seconds must be a positive integer", $name));
            }

            $definitions[] = [
                'name' => $name,
                'expression' => $expression,
                'handler' => $handler,
                'timezone' => is_string($timezone) ? $timezone : null,
                'withoutOverlapping' => $withoutOverlapping,
                'lockTtlSeconds' => $lockTtlSeconds,
            ];
        }

        return $definitions;
    }

    private static function normalizeHandler(Application $app, mixed $handler, string $taskName): callable|JobInterface
    {
        if ($handler instanceof JobInterface) {
            return $handler;
        }

        if (is_string($handler)) {
            $id = trim($handler);

            if ($id === '') {
                throw new InvalidSchedulerException(sprintf("Scheduler task '%s' handler must not be empty", $taskName));
            }

            $container = $app->getContainer();

            if ($container->has($id) || class_exists($id)) {
                return static function () use ($app, $id, $taskName): mixed {
                    $resolved = $app->get($id);

                    if ($resolved instanceof JobInterface) {
                        return $resolved->handle();
                    }

                    if (is_callable($resolved)) {
                        return $resolved();
                    }

                    if (is_object($resolved) && method_exists($resolved, 'handle')) {
                        return $resolved->handle();
                    }

                    throw new InvalidSchedulerException(sprintf(
                        "Scheduler task '%s' handler '%s' must be callable or implement %s",
                        $taskName,
                        $id,
                        JobInterface::class,
                    ));
                };
            }

            if (is_callable($handler)) {
                return $handler;
            }

            throw new InvalidSchedulerException(sprintf(
                "Scheduler task '%s' handler '%s' is not a registered service, class or callable",
                $taskName,
                $id,
            ));
        }

        if (is_callable($handler)) {
            return $handler;
        }

        throw new InvalidSchedulerException(sprintf(
            "Scheduler task '%s' handler must be callable, JobInterface or service id/class string",
            $taskName,
        ));
    }

    /**
     * @param array<string, mixed> $schedulerConfig
     */
    private static function buildStore(Application $app, array $schedulerConfig): SchedulerStoreInterface
    {
        $store = $schedulerConfig['store'] ?? 'memory';

        if ($store instanceof SchedulerStoreInterface) {
            return $store;
        }

        if (is_string($store)) {
            $driver = strtolower(trim($store));
            $prefix = $driver === 'redis'
                ? ($schedulerConfig['prefix'] ?? 'renesans:scheduler:')
                : null;

            if ($driver === 'memory') {
                return new InMemorySchedulerStore();
            }

            if ($driver === 'redis') {
                if (!is_string($prefix)) {
                    throw new InvalidSchedulerException("Configuration 'scheduler.prefix' must be a non-empty string");
                }

                return new RedisSchedulerStore(self::resolveRedisClient($app, null), $prefix);
            }

            throw new InvalidSchedulerException(sprintf("Unsupported scheduler store '%s'", $store));
        }

        if (!is_array($store)) {
            throw new InvalidSchedulerException("Configuration 'scheduler.store' must be a string, array or SchedulerStoreInterface");
        }

        $driver = strtolower((string) ($store['driver'] ?? 'memory'));

        if ($driver === 'memory') {
            return new InMemorySchedulerStore();
        }

        if ($driver === 'redis') {
            $prefix = $store['prefix'] ?? 'renesans:scheduler:';

            if (!is_string($prefix)) {
                throw new InvalidSchedulerException("Configuration 'scheduler.store.prefix' must be a non-empty string");
            }

            return new RedisSchedulerStore(self::resolveRedisClient($app, $store['client'] ?? null), $prefix);
        }

        throw new InvalidSchedulerException(sprintf("Unsupported scheduler store driver '%s'", $driver));
    }

    private static function resolveRedisClient(Application $app, mixed $client): RedisClient
    {
        $container = $app->getContainer();

        if (is_string($client)) {
            if (!$container->isRegistered($client) && !class_exists($client)) {
                throw new InvalidSchedulerException(sprintf('Scheduler Redis client service "%s" is not registered', $client));
            }

            $client = $container->get($client);
        } elseif ($client === null) {
            if (!$container->isRegistered(RedisClient::class)) {
                throw new InvalidSchedulerException(
                    'Scheduler Redis store requires a registered RedisClient service or "store.client" option',
                );
            }

            $client = $container->get(RedisClient::class);
        }

        if (!$client instanceof RedisClient) {
            throw new InvalidSchedulerException('Scheduler Redis store client must be a RedisClient instance');
        }

        return $client;
    }

    private static function resolveLogger(Application $app): ?LoggerInterface
    {
        $container = $app->getContainer();

        if (!$container->isRegistered(LoggerInterface::class)) {
            return null;
        }

        $logger = $container->get(LoggerInterface::class);

        if (!$logger instanceof LoggerInterface) {
            throw new InvalidSchedulerException('Scheduler logger must implement ' . LoggerInterface::class);
        }

        return $logger;
    }

    /**
     * @param list<class-string> $commands
     */
    private static function registerConsoleCommands(Application $app, array $commands): void
    {
        $config = $app->getConfig();
        $console = $config->get('console');

        if ($console === null) {
            $console = [];
        }

        if (!is_array($console)) {
            return;
        }

        $configured = $console['commands'] ?? [];

        if (!is_array($configured)) {
            return;
        }

        foreach ($commands as $commandClass) {
            $present = false;

            foreach ($configured as $entry) {
                if ($entry === $commandClass || (is_object($entry) && $entry instanceof $commandClass)) {
                    $present = true;
                    break;
                }
            }

            if (!$present) {
                $configured[] = $commandClass;
            }
        }

        $console['commands'] = $configured;
        $config->set('console', $console);
    }
}
