<?php

declare(strict_types=1);

namespace Renesans\Queue;

use Closure;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Renesans\Database\ConnectionInterface;
use Renesans\Queue\Exception\QueueException;
use Renesans\Redis\RedisClient;

final class QueueManager
{
    /**
     * @var array<string, Queue>
     */
    private array $queues = [];

    /**
     * @param array<string, QueueDriverInterface|Closure> $drivers
     * @param array<string, mixed> $connectionOptions
     */
    public function __construct(
        private array $drivers = [],
        private readonly ?QueueOptions $options = null,
        private readonly ?JobHandlerResolverInterface $resolver = null,
        private readonly ?JobSerializerInterface $serializer = null,
        private readonly ?ClockInterface $clock = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?string $defaultDriver = null,
        private readonly array $connectionOptions = [],
    ) {
        foreach ($this->drivers as $name => $ignored) {
            if (trim($name) === '') {
                throw new InvalidArgumentException('Queue driver name must not be empty');
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromConfig(
        array $config,
        ?JobHandlerResolverInterface $resolver = null,
        ?JobSerializerInterface $serializer = null,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
    ): self {
        $clock ??= new SystemClock();
        $serializer ??= new DefaultJobSerializer();
        $globalOptionsConfig = [];

        if (array_key_exists('options', $config)) {
            if (!is_array($config['options'])) {
                throw new QueueException('Queue config "options" must be an array');
            }

            /** @var array<string, mixed> $globalOptionsConfig */
            $globalOptionsConfig = $config['options'];
        }

        $connections = $config['connections'] ?? [];

        if (!is_array($connections)) {
            throw new QueueException('Queue config "connections" must be an array');
        }

        $drivers = [];
        $connectionOptions = [];

        foreach ($connections as $name => $connectionConfig) {
            if (!is_string($name) || trim($name) === '') {
                throw new QueueException('Queue connection name must be a non-empty string');
            }

            if (!is_array($connectionConfig)) {
                throw new QueueException(sprintf('Queue connection "%s" config must be an array', $name));
            }

            $connectionOptionsConfig = [];

            if (array_key_exists('options', $connectionConfig)) {
                if (!is_array($connectionConfig['options'])) {
                    throw new QueueException(sprintf('Queue connection "%s" options must be an array', $name));
                }

                /** @var array<string, mixed> $connectionOptionsConfig */
                $connectionOptionsConfig = $connectionConfig['options'];
            }

            $options = QueueOptions::fromArray(array_merge($globalOptionsConfig, $connectionOptionsConfig));
            $connectionOptions[$name] = $options;
            $driverName = strtolower((string) ($connectionConfig['driver'] ?? 'memory'));

            $drivers[$name] = match ($driverName) {
                'memory', 'in_memory', 'in-memory' => new InMemoryQueueDriver($options, $clock),
                'redis' => self::redisDriver($connectionConfig, $options, $serializer),
                'database', 'db' => self::databaseDriver($connectionConfig, $options, $serializer),
                default => throw new QueueException(sprintf(
                    'Unsupported queue driver "%s" for connection "%s"',
                    $driverName,
                    $name,
                )),
            };
        }

        $default = $config['default'] ?? null;

        if ($default !== null && !is_string($default)) {
            throw new QueueException('Queue config "default" must be a string');
        }

        return new self(
            drivers: $drivers,
            options: QueueOptions::fromArray($globalOptionsConfig),
            resolver: $resolver ?? new HandlerRegistry(),
            serializer: $serializer,
            clock: $clock,
            logger: $logger,
            defaultDriver: $default,
            connectionOptions: $connectionOptions,
        );
    }

    public function register(string $name, QueueDriverInterface|Closure $driver): void
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Queue driver name must not be empty');
        }

        $this->drivers[$name] = $driver;
        unset($this->queues[$name]);
    }

    public function connection(?string $name = null): QueueDriverInterface
    {
        $resolvedName = $this->resolveName($name);
        $driver = $this->drivers[$resolvedName];

        if ($driver instanceof Closure) {
            $created = $driver();

            if (!$created instanceof QueueDriverInterface) {
                throw new QueueException(sprintf('Queue driver factory for "%s" must return QueueDriverInterface', $resolvedName));
            }

            $driver = $created;
            $this->drivers[$resolvedName] = $driver;
        }

        return $driver;
    }

    public function queue(?string $name = null): Queue
    {
        $resolvedName = $this->resolveName($name);

        return $this->queues[$resolvedName] ??= new Queue(
            $this->connection($resolvedName),
            $this->resolver ?? new HandlerRegistry(),
            $this->connectionOptions[$resolvedName] ?? $this->options,
            $this->serializer,
            $this->clock,
            $this->logger,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function push(
        string|callable|JobInterface $job,
        array $payload = [],
        string $queue = 'default',
        int $delaySeconds = 0,
        ?int $maxAttempts = null,
        ?string $connection = null,
        ?float $timeout = null,
        ?string $uniqueId = null,
    ): string {
        return $this->queue($connection)->push($job, $payload, $queue, $delaySeconds, $maxAttempts, $timeout, $uniqueId);
    }

    public function dispatch(JobInterface $job, ?string $queue = null, ?string $connection = null): string
    {
        return $this->queue($connection)->dispatch($job, $queue);
    }

    public function worker(
        ?string $connection = null,
        ?WorkerOptions $workerOptions = null,
        ?LoggerInterface $logger = null,
        ?callable $onJobProcessed = null,
        ?callable $onJobFailed = null,
    ): Worker {
        return $this->queue($connection)->worker($workerOptions, $logger, $onJobProcessed, $onJobFailed);
    }

    public function work(
        string $queue = 'default',
        int $maxJobs = 0,
        ?WorkerOptions $workerOptions = null,
        ?string $connection = null,
    ): int {
        return $this->queue($connection)->work($queue, $maxJobs, $workerOptions);
    }

    public function size(string $queue = 'default', ?string $connection = null): int
    {
        return $this->queue($connection)->size($queue);
    }

    /**
     * @return list<FailedJob>
     */
    public function failedJobs(string $queue = 'default', ?int $limit = null, ?string $connection = null): array
    {
        return $this->queue($connection)->failedJobs($queue, $limit);
    }

    public function clear(string $queue = 'default', ?string $connection = null): void
    {
        $this->queue($connection)->clear($queue);
    }

    public function purgeFailed(string $queue = 'default', ?string $connection = null): int
    {
        return $this->queue($connection)->purgeFailed($queue);
    }

    public function retryFailed(string $queue = 'default', ?string $id = null, ?string $connection = null): int
    {
        return $this->queue($connection)->retryFailed($queue, $id);
    }

    private function resolveName(?string $name): string
    {
        $resolved = $name ?? $this->defaultDriver;

        if ($resolved === null || $resolved === '') {
            if ($this->drivers === []) {
                throw new QueueException('No queue drivers are configured');
            }

            $resolved = (string) array_key_first($this->drivers);
        }

        if (!isset($this->drivers[$resolved])) {
            throw new QueueException(sprintf('Queue connection "%s" is not configured', $resolved));
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function redisDriver(
        array $config,
        QueueOptions $options,
        JobSerializerInterface $serializer,
    ): RedisQueueDriver {
        $client = $config['client'] ?? null;

        if (!$client instanceof RedisClient) {
            throw new QueueException('Redis queue connection requires a "client" RedisClient instance');
        }

        $prefix = $config['prefix'] ?? 'renesans:queue:';

        if (!is_string($prefix)) {
            throw new QueueException('Redis queue connection "prefix" must be a string');
        }

        $ttl = $config['payload_ttl'] ?? null;

        if ($ttl !== null && !is_int($ttl)) {
            throw new QueueException('Redis queue connection "payload_ttl" must be an integer or null');
        }

        return new RedisQueueDriver($client, $options, $prefix, $ttl, $serializer);
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function databaseDriver(
        array $config,
        QueueOptions $options,
        JobSerializerInterface $serializer,
    ): DatabaseQueueDriver {
        $connection = $config['connection'] ?? null;

        if (!$connection instanceof ConnectionInterface) {
            throw new QueueException('Database queue connection requires a "connection" ConnectionInterface instance');
        }

        $prefix = $config['table_prefix'] ?? '';

        if (!is_string($prefix)) {
            throw new QueueException('Database queue connection "table_prefix" must be a string');
        }

        $jobsTable = $config['jobs_table'] ?? null;

        if ($jobsTable !== null && !is_string($jobsTable)) {
            throw new QueueException('Database queue connection "jobs_table" must be a string or null');
        }

        $failedTable = $config['failed_table'] ?? null;

        if ($failedTable !== null && !is_string($failedTable)) {
            throw new QueueException('Database queue connection "failed_table" must be a string or null');
        }

        return new DatabaseQueueDriver($connection, $options, $prefix, $jobsTable, $failedTable, $serializer);
    }
}
