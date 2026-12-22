<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Instrumentation;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\Result;
use Renesans\Http\Message\Request;
use Renesans\Observability\Exception\ObservabilityException;
use Renesans\Observability\Instrumentation\InstrumentedConnection;
use Renesans\Observability\Instrumentation\InstrumentedHttpClient;
use Renesans\Observability\Instrumentation\InstrumentedQueueDriver;
use Renesans\Observability\Instrumentation\InstrumentedRedisClient;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Bindings\Observability\ObservabilityServiceProvider;
use Renesans\Observability\Tests\Support\FakeDatabaseConnection;
use Renesans\Observability\Tests\Support\FakeHttpClient;
use Renesans\Queue\InMemoryQueueDriver;
use Renesans\Queue\QueueDriverInterface;
use Renesans\Queue\QueueOptions;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Throwable;

final class InstrumentationServiceProviderTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            $entries = is_dir($path) ? scandir($path) : false;

            if ($entries !== false) {
                foreach ($entries as $entry) {
                    if ($entry !== '.' && $entry !== '..') {
                        @unlink($path . '/' . $entry);
                    }
                }
            }

            @rmdir($path);
        }

        $this->paths = [];
    }

    private function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-observability-instrumentation-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config): Application
    {
        $app = new Application($this->tempDirectory(), new Config($config), new Env());
        $app->register(new ObservabilityServiceProvider());
        $app->boot();

        return $app;
    }

    #[Test]
    public function instrumentationIsDisabledByDefault(): void
    {
        $app = $this->app([]);
        $container = $app->getContainer();

        self::assertFalse($container->isRegistered(InstrumentedConnection::class));
        self::assertFalse($container->isRegistered(InstrumentedQueueDriver::class));
        self::assertFalse($container->isRegistered(InstrumentedHttpClient::class));
        self::assertFalse($container->isRegistered(InstrumentedRedisClient::class));
        $app->shutdown();
    }

    #[Test]
    public function registersConfiguredDecoratorsAndSharesObservabilityServices(): void
    {
        $connection = new FakeDatabaseConnection('pgsql');
        $driver = new InMemoryQueueDriver(new QueueOptions());
        $httpClient = new FakeHttpClient();
        $redisClient = new RedisClient(new RedisOptions(host: '127.0.0.1', port: 1, database: 1));
        $app = new Application($this->tempDirectory(), new Config([
            'observability' => [
                'instrumentation' => [
                    'database' => ['enabled' => true],
                    'queue' => ['enabled' => true],
                    'http_client' => ['enabled' => true],
                    'redis' => ['enabled' => true],
                ],
            ],
        ]), new Env());
        $container = $app->getContainer();
        $container->value(ConnectionInterface::class, $connection);
        $container->value(QueueDriverInterface::class, $driver);
        $container->value(ClientInterface::class, $httpClient);
        $container->value(RedisClient::class, $redisClient);
        $app->register(new ObservabilityServiceProvider());
        $app->boot();

        $instrumentedConnection = $app->get(InstrumentedConnection::class);
        self::assertInstanceOf(InstrumentedConnection::class, $instrumentedConnection);
        self::assertSame($instrumentedConnection, $app->get(InstrumentedConnection::class));
        $instrumentedConnection->query('SELECT 1');

        $instrumentedQueue = $app->get(InstrumentedQueueDriver::class);
        self::assertInstanceOf(InstrumentedQueueDriver::class, $instrumentedQueue);
        self::assertSame($instrumentedQueue, $app->get(InstrumentedQueueDriver::class));
        self::assertSame(0, $instrumentedQueue->size('default'));

        $instrumentedHttp = $app->get(InstrumentedHttpClient::class);
        self::assertInstanceOf(InstrumentedHttpClient::class, $instrumentedHttp);
        self::assertSame($instrumentedHttp, $app->get(InstrumentedHttpClient::class));
        $instrumentedHttp->sendRequest(new Request('GET', 'http://example.test/orders'));

        $instrumentedRedis = $app->get(InstrumentedRedisClient::class);
        self::assertInstanceOf(InstrumentedRedisClient::class, $instrumentedRedis);
        self::assertSame($instrumentedRedis, $app->get(InstrumentedRedisClient::class));
        self::assertSame('PONG', $instrumentedRedis->handleCommand('PING', static fn (): string => 'PONG'));
        $instrumentedRedis->detach();

        $metrics = $app->get(MetricsRegistry::class);
        $rendered = $metrics->render();
        self::assertStringContainsString('db_queries_total{system="postgres",operation="SELECT",status="ok"} 1', $rendered);
        self::assertStringContainsString('queue_size{queue="default"} 0', $rendered);
        self::assertStringContainsString(
            'http_client_requests_total{method="GET",host="example.test",status="200"} 1',
            $rendered,
        );
        self::assertStringContainsString('redis_commands_total{command="PING",status="ok"} 1', $rendered);

        $app->shutdown();
    }

    #[Test]
    public function supportsConfiguredDecoratorClassAndInnerServiceId(): void
    {
        $connection = new FakeDatabaseConnection('sqlite');
        $app = new Application($this->tempDirectory(), new Config([
            'observability' => [
                'instrumentation' => [
                    'database' => [
                        'enabled' => true,
                        'connection' => 'custom.connection',
                        'class' => CustomConnectionDecorator::class,
                    ],
                ],
            ],
        ]), new Env());
        $app->getContainer()->value('custom.connection', $connection);
        $app->register(new ObservabilityServiceProvider());
        $app->boot();

        $decorator = $app->get(InstrumentedConnection::class);
        self::assertInstanceOf(CustomConnectionDecorator::class, $decorator);
        self::assertSame('sqlite', $decorator->getDriverName());
        self::assertInstanceOf(Result::class, $decorator->query('SELECT 1'));
        self::assertSame(1, $connection->queries === [] ? 0 : 1);

        $app->shutdown();
    }

    #[Test]
    public function rejectsInvalidInstrumentationConfiguration(): void
    {
        $cases = [
            [
                ['observability' => ['instrumentation' => 'invalid']],
                InstrumentedConnection::class,
            ],
            [
                ['observability' => ['instrumentation' => ['database' => 'invalid']]],
                InstrumentedConnection::class,
            ],
            [
                ['observability' => ['instrumentation' => ['database' => ['enabled' => 'yes']]]],
                InstrumentedConnection::class,
            ],
            [
                ['observability' => ['instrumentation' => ['database' => ['enabled' => true, 'class' => '']]]],
                InstrumentedConnection::class,
            ],
            [
                ['observability' => ['instrumentation' => ['database' => ['enabled' => true, 'class' => 'Missing\\Decorator']]]],
                InstrumentedConnection::class,
            ],
            [
                ['observability' => ['instrumentation' => ['database' => ['enabled' => true, 'connection' => 123]]]],
                InstrumentedConnection::class,
            ],
            [
                ['observability' => ['instrumentation' => ['database' => ['enabled' => true]]]],
                InstrumentedConnection::class,
            ],
            [
                ['observability' => ['instrumentation' => ['queue' => ['enabled' => true]]]],
                InstrumentedQueueDriver::class,
            ],
            [
                ['observability' => ['instrumentation' => ['http_client' => ['enabled' => true]]]],
                InstrumentedHttpClient::class,
            ],
            [
                ['observability' => ['instrumentation' => ['redis' => ['enabled' => true]]]],
                InstrumentedRedisClient::class,
            ],
        ];

        foreach ($cases as [$config, $serviceId]) {
            $app = new Application($this->tempDirectory(), new Config($config), new Env());
            $app->register(new ObservabilityServiceProvider());

            try {
                $app->boot();
                $app->get($serviceId);
                self::fail('Expected ObservabilityException for config: ' . json_encode($config));
            } catch (ObservabilityException) {
                self::addToAssertionCount(1);
            } finally {
                if (!$app->isShutdown()) {
                    try {
                        $app->shutdown();
                    } catch (Throwable) {
                    }
                }
            }
        }
    }
}

final class CustomConnectionDecorator implements ConnectionInterface
{
    public function __construct(
        private readonly ConnectionInterface $inner,
        ?MetricsRegistry $metrics = null,
        ?\Renesans\Observability\Tracing\Tracer $tracer = null,
    ) {
        unset($metrics, $tracer);
    }

    public function query(string $sql, array $params = []): Result
    {
        return $this->inner->query($sql, $params);
    }

    public function execute(string $sql, array $params = []): Result
    {
        return $this->inner->execute($sql, $params);
    }

    public function transaction(callable $callback): mixed
    {
        return $this->inner->transaction($callback);
    }

    public function beginTransaction(): void
    {
        $this->inner->beginTransaction();
    }

    public function commit(): void
    {
        $this->inner->commit();
    }

    public function rollBack(): void
    {
        $this->inner->rollBack();
    }

    public function inTransaction(): bool
    {
        return $this->inner->inTransaction();
    }

    public function lastInsertId(): ?string
    {
        return $this->inner->lastInsertId();
    }

    public function isClosed(): bool
    {
        return $this->inner->isClosed();
    }

    public function close(): void
    {
        $this->inner->close();
    }

    public function getDriverName(): string
    {
        return $this->inner->getDriverName();
    }
}
