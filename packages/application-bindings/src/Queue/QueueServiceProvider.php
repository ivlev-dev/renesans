<?php

declare(strict_types=1);

namespace Renesans\Bindings\Queue;

use Renesans\Queue\ClockInterface;
use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\JobHandlerResolverInterface;
use Renesans\Queue\JobSerializerInterface;
use Renesans\Queue\Queue;
use Renesans\Queue\QueueManager;
use Renesans\Queue\Worker;
use Renesans\Queue\WorkerOptions;
use Psr\Log\LoggerInterface;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Database\ConnectionInterface;
use Renesans\Bindings\Queue\Command\QueueFailedCommand;
use Renesans\Bindings\Queue\Command\QueueFlushCommand;
use Renesans\Bindings\Queue\Command\QueueRetryCommand;
use Renesans\Bindings\Queue\Command\QueueWorkCommand;
use Renesans\Queue\Exception\QueueException;
use Renesans\Redis\RedisClient;
use Throwable;

final class QueueServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        $config = $app->getConfig();
        $queueConfig = $config->get('queue');

        if ($queueConfig === null) {
            $queueConfig = [];
        }

        if (!is_array($queueConfig)) {
            throw new QueueException("Configuration 'queue' must be an array");
        }

        /** @var array<string, mixed> $queueConfig */
        $workerConfig = $queueConfig['worker'] ?? [];

        if (!is_array($workerConfig)) {
            throw new QueueException("Configuration 'queue.worker' must be an array");
        }

        try {
            /** @var array<string, mixed> $workerConfig */
            $workerOptions = WorkerOptions::fromArray($workerConfig);
        } catch (Throwable $error) {
            throw new QueueException('Invalid queue worker configuration: ' . $error->getMessage(), 0, $error);
        }

        $container = $app->getContainer();
        self::registerHandlerResolver($container);
        $container->value(WorkerOptions::class, $workerOptions);

        $container->singleton(QueueManager::class, static function (Application $app) use ($queueConfig): QueueManager {
            $container = $app->getContainer();
            $managerConfig = self::buildManagerConfig($app, $queueConfig);
            $resolver = self::resolveResolver($app);
            $serializer = self::resolveSerializer($app);
            $clock = self::resolveClock($app);
            $logger = self::resolveLogger($app);

            return QueueManager::fromConfig(
                $managerConfig,
                $resolver,
                $serializer,
                $clock,
                $logger,
            );
        });

        $container->singleton(Queue::class, static function () use ($container): Queue {
            $manager = $container->get(QueueManager::class);

            if (!$manager instanceof QueueManager) {
                throw new QueueException('QueueManager service is invalid');
            }

            return $manager->queue();
        });

        $container->singleton(Worker::class, static function () use ($container, $workerOptions): Worker {
            $manager = $container->get(QueueManager::class);

            if (!$manager instanceof QueueManager) {
                throw new QueueException('QueueManager service is invalid');
            }

            return $manager->worker(workerOptions: $workerOptions);
        });

        self::registerConsoleCommands($app, [
            QueueWorkCommand::class,
            QueueFailedCommand::class,
            QueueRetryCommand::class,
            QueueFlushCommand::class,
        ]);
    }

    public function boot(Application $app): void
    {
    }

    private static function registerHandlerResolver(\Renesans\DI\Container $container): void
    {
        if (
            !$container->isRegistered(HandlerRegistry::class)
            && !$container->isRegistered(JobHandlerResolverInterface::class)
        ) {
            $container->singleton(HandlerRegistry::class, static fn (): HandlerRegistry => new HandlerRegistry(true));
        }

        if (!$container->isRegistered(JobHandlerResolverInterface::class)) {
            $container->alias(JobHandlerResolverInterface::class, HandlerRegistry::class);
        }
    }

    /**
     * @param array<string, mixed> $queueConfig
     * @return array<string, mixed>
     */
    private static function buildManagerConfig(Application $app, array $queueConfig): array
    {
        $connections = $queueConfig['connections'] ?? null;

        if ($connections === null) {
            $connections = [];
        }

        if (!is_array($connections)) {
            throw new QueueException("Configuration 'queue.connections' must be an array");
        }

        if ($connections === []) {
            $connections = [
                'default' => ['driver' => 'memory'],
            ];
        }

        /** @var array<int|string, mixed> $connections */
        $prepared = [];

        foreach ($connections as $name => $connectionConfig) {
            if (!is_string($name) || trim($name) === '') {
                throw new QueueException('Queue connection name must be a non-empty string');
            }

            if (!is_array($connectionConfig)) {
                throw new QueueException(sprintf("Configuration 'queue.connections.%s' must be an array", $name));
            }

            /** @var array<string, mixed> $connectionConfig */
            $driver = strtolower((string) ($connectionConfig['driver'] ?? 'memory'));

            if ($driver === 'redis') {
                $connectionConfig = self::prepareRedisConnection($app, $name, $connectionConfig);
            } elseif ($driver === 'database' || $driver === 'db') {
                $connectionConfig = self::prepareDatabaseConnection($app, $name, $connectionConfig);
            }

            $prepared[$name] = $connectionConfig;
        }

        $managerConfig = ['connections' => $prepared];

        if (array_key_exists('default', $queueConfig)) {
            $managerConfig['default'] = $queueConfig['default'];
        }

        if (array_key_exists('options', $queueConfig)) {
            $managerConfig['options'] = $queueConfig['options'];
        }

        return $managerConfig;
    }

    /**
     * @param array<string, mixed> $connectionConfig
     * @return array<string, mixed>
     */
    private static function prepareRedisConnection(Application $app, string $name, array $connectionConfig): array
    {
        $container = $app->getContainer();
        $client = $connectionConfig['client'] ?? null;

        if (is_string($client)) {
            $client = self::resolveService($app, $client, RedisClient::class, sprintf(
                'Queue Redis connection "%s" client must be a registered service id or RedisClient',
                $name,
            ));
        } elseif ($client === null) {
            if (!$container->isRegistered(RedisClient::class)) {
                throw new QueueException(sprintf(
                    'Queue Redis connection "%s" requires a registered RedisClient service or "client" option',
                    $name,
                ));
            }

            $client = $container->get(RedisClient::class);
        }

        if (!$client instanceof RedisClient) {
            throw new QueueException(sprintf(
                'Queue Redis connection "%s" client must be a RedisClient instance',
                $name,
            ));
        }

        $connectionConfig['client'] = $client;

        return $connectionConfig;
    }

    /**
     * @param array<string, mixed> $connectionConfig
     * @return array<string, mixed>
     */
    private static function prepareDatabaseConnection(Application $app, string $name, array $connectionConfig): array
    {
        $container = $app->getContainer();
        $connection = $connectionConfig['connection'] ?? null;

        if ($connection === null) {
            if (!$container->isRegistered(ConnectionInterface::class)) {
                throw new QueueException(sprintf(
                    'Queue database connection "%s" requires a registered ConnectionInterface service or "connection" option',
                    $name,
                ));
            }

            $connection = $container->get(ConnectionInterface::class);
        } elseif (is_string($connection)) {
            $resolved = null;

            foreach ([
                $connection,
                'database.connection.' . $connection,
                'database.' . $connection,
                'db.' . $connection,
            ] as $candidate) {
                if ($container->isRegistered($candidate)) {
                    $resolved = $container->get($candidate);
                    break;
                }
            }

            if ($resolved === null) {
                throw new QueueException(sprintf(
                    'Queue database connection "%s" references unknown service "%s"',
                    $name,
                    $connection,
                ));
            }

            $connection = $resolved;
        }

        if (!$connection instanceof ConnectionInterface) {
            throw new QueueException(sprintf(
                'Queue database connection "%s" must be a ConnectionInterface instance',
                $name,
            ));
        }

        $connectionConfig['connection'] = $connection;

        return $connectionConfig;
    }

    private static function resolveResolver(Application $app): JobHandlerResolverInterface
    {
        $container = $app->getContainer();
        $id = $container->isRegistered(JobHandlerResolverInterface::class)
            ? JobHandlerResolverInterface::class
            : HandlerRegistry::class;

        if (!$container->isRegistered($id)) {
            throw new QueueException('Queue handler resolver is not registered: ' . $id);
        }

        $resolver = $container->get($id);

        if (!$resolver instanceof JobHandlerResolverInterface) {
            throw new QueueException('Queue handler resolver must implement ' . JobHandlerResolverInterface::class);
        }

        return $resolver;
    }

    private static function resolveSerializer(Application $app): ?JobSerializerInterface
    {
        $container = $app->getContainer();

        if (!$container->isRegistered(JobSerializerInterface::class)) {
            return null;
        }

        $serializer = $container->get(JobSerializerInterface::class);

        if (!$serializer instanceof JobSerializerInterface) {
            throw new QueueException('Queue serializer must implement ' . JobSerializerInterface::class);
        }

        return $serializer;
    }

    private static function resolveClock(Application $app): ?ClockInterface
    {
        $container = $app->getContainer();

        if (!$container->isRegistered(ClockInterface::class)) {
            return null;
        }

        $clock = $container->get(ClockInterface::class);

        if (!$clock instanceof ClockInterface) {
            throw new QueueException('Queue clock must implement ' . ClockInterface::class);
        }

        return $clock;
    }

    private static function resolveLogger(Application $app): ?LoggerInterface
    {
        $container = $app->getContainer();

        if (!$container->isRegistered(LoggerInterface::class)) {
            return null;
        }

        $logger = $container->get(LoggerInterface::class);

        if (!$logger instanceof LoggerInterface) {
            throw new QueueException('Queue logger must implement ' . LoggerInterface::class);
        }

        return $logger;
    }

    /**
     * @template T of object
     * @param class-string<T> $type
     * @return T
     */
    private static function resolveService(Application $app, string $id, string $type, string $errorMessage): object
    {
        $container = $app->getContainer();

        if (!$container->isRegistered($id) && !class_exists($id)) {
            throw new QueueException($errorMessage);
        }

        $service = $container->get($id);

        if (!$service instanceof $type) {
            throw new QueueException($errorMessage);
        }

        return $service;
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
