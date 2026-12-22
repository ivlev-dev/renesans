<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use Psr\Log\NullLogger;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Console\AbstractCommand;
use Renesans\Bindings\Console\ConsoleKernel;
use Renesans\Console\Input;
use Renesans\Console\Output;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\Bindings\Queue\Command\QueueFailedCommand;
use Renesans\Bindings\Queue\Command\QueueFlushCommand;
use Renesans\Bindings\Queue\Command\QueueRetryCommand;
use Renesans\Bindings\Queue\Command\QueueWorkCommand;
use Renesans\Queue\Exception\QueueException;
use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\InMemoryQueueDriver;
use Renesans\Queue\JobHandlerResolverInterface;
use Renesans\Queue\Queue;
use Renesans\Queue\QueueManager;
use Renesans\Queue\QueueSchema;
use Renesans\Bindings\Queue\QueueServiceProvider;
use Renesans\Queue\Worker;
use Renesans\Queue\WorkerOptions;
use Throwable;

final class QueueServiceProviderTest extends QueueTestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            $this->removePath($path);
        }

        $this->paths = [];
        parent::tearDown();
    }

    private function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-queue-provider-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    private function removePath(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);

        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $this->removePath($path . '/' . $entry);
            }
        }

        @rmdir($path);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config): Application
    {
        $app = new Application($this->tempDirectory(), new Config($config), new Env());
        $app->register(new QueueServiceProvider());
        $app->boot();

        return $app;
    }

    #[Test]
    public function registersDefaultMemoryStackAndConfiguredWorkerOptions(): void
    {
        $app = $this->app([
            'queue' => [
                'options' => [
                    'default_queue' => 'emails',
                    'max_attempts' => 4,
                ],
                'worker' => [
                    'max_jobs' => 5,
                    'max_time' => 2.5,
                    'memory_limit_bytes' => 67_108_864,
                    'sleep_seconds' => 0.05,
                    'visibility_timeout' => 45,
                    'stop_when_empty' => true,
                ],
            ],
        ]);

        $manager = $app->get(QueueManager::class);
        $queue = $app->get(Queue::class);
        $worker = $app->get(Worker::class);
        $registry = $app->get(HandlerRegistry::class);

        self::assertInstanceOf(QueueManager::class, $manager);
        self::assertSame($manager, $app->get(QueueManager::class));
        self::assertInstanceOf(InMemoryQueueDriver::class, $manager->connection());
        self::assertInstanceOf(Queue::class, $queue);
        self::assertSame($queue, $app->get(Queue::class));
        self::assertSame('emails', $queue->options()->defaultQueue);
        self::assertSame(4, $queue->options()->maxAttempts);
        self::assertInstanceOf(Worker::class, $worker);
        self::assertSame($worker, $app->get(Worker::class));
        self::assertSame($registry, $app->get(JobHandlerResolverInterface::class));

        $options = $worker->getOptions();
        self::assertSame(5, $options->maxJobs);
        self::assertSame(2.5, $options->maxTime);
        self::assertSame(67_108_864, $options->memoryLimitBytes);
        self::assertSame(0.05, $options->sleepSeconds);
        self::assertSame(45, $options->visibilityTimeout);
        self::assertTrue($options->stopWhenEmpty);

        $app->shutdown();
    }

    #[Test]
    public function resolvesDatabaseConnectionFromContainerAndRegisteredLogger(): void
    {
        $path = $this->tempDirectory() . '/queue.sqlite';
        $connection = $this->runCoroutine(fn (): ConnectionInterface => (new SqliteDriver())->connect(
            new ConnectionOptions(driver: 'sqlite', database: $path),
            $this->loop,
        ));
        $logger = new NullLogger();

        $app = new Application($this->tempDirectory(), new Config([
            'queue' => [
                'connections' => [
                    'sqlite' => [
                        'driver' => 'database',
                        'connection' => ConnectionInterface::class,
                        'table_prefix' => 'app_',
                    ],
                ],
            ],
        ]), new Env());
        $app->getContainer()->value(ConnectionInterface::class, $connection);
        $app->getContainer()->value(\Psr\Log\LoggerInterface::class, $logger);
        $app->register(new QueueServiceProvider());
        $app->boot();

        try {
            $manager = $app->get(QueueManager::class);
            self::assertInstanceOf(QueueManager::class, $manager);
            self::assertInstanceOf(\Renesans\Queue\DatabaseQueueDriver::class, $manager->connection('sqlite'));

            $this->runCoroutine(static function () use ($manager, $connection): void {
                $schema = new QueueSchema('app_');
                $schema->create($connection);
                $manager->push('test.job', ['x' => 1], 'default', 0, null, 'sqlite');
                self::assertSame(1, $manager->size('default', 'sqlite'));
            });

            $app->shutdown();
        } finally {
            $this->runCoroutine(static function () use ($connection): void {
                if (!$connection->isClosed()) {
                    $connection->close();
                }
            });
        }
    }

    #[Test]
    public function rejectsInvalidConfigurationAndMissingDependencies(): void
    {
        $invalidConfigs = [
            ['queue' => 'invalid'],
            ['queue' => ['worker' => 'invalid']],
            ['queue' => ['worker' => ['max_jobs' => 'bad']]],
            ['queue' => ['worker' => ['max_jobs' => -1]]],
            ['queue' => ['connections' => 'invalid']],
            ['queue' => ['connections' => ['default' => ['driver' => 'redis']]]],
            ['queue' => ['connections' => ['default' => ['driver' => 'database']]]],
            ['queue' => ['connections' => ['default' => ['driver' => 'redis', 'client' => 'missing.client']]]],
        ];

        foreach ($invalidConfigs as $config) {
            $app = new Application($this->tempDirectory(), new Config($config), new Env());
            $app->register(new QueueServiceProvider());

            try {
                $app->boot();
                $app->get(QueueManager::class);
                self::fail('Expected QueueException for invalid queue configuration');
            } catch (QueueException) {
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

    #[Test]
    public function registersConsoleCommandsPreservingExistingEntries(): void
    {
        $existing = new class () extends AbstractCommand {
            public function name(): string
            {
                return 'existing';
            }

            public function execute(Input $input, Output $output): int
            {
                return 0;
            }
        };

        $app = $this->app([
            'console' => [
                'commands' => [$existing, QueueWorkCommand::class],
            ],
        ]);

        $commands = $app->getConfig()->get('console.commands');
        self::assertIsArray($commands);
        self::assertContains($existing, $commands);
        self::assertContains(QueueWorkCommand::class, $commands);
        self::assertContains(QueueFailedCommand::class, $commands);
        self::assertContains(QueueRetryCommand::class, $commands);
        self::assertContains(QueueFlushCommand::class, $commands);
        self::assertSame(1, count(array_filter($commands, static fn (mixed $entry): bool => $entry === QueueWorkCommand::class)));

        $console = (new ConsoleKernel($app))->getConsole();
        self::assertTrue($console->has('queue:work'));
        self::assertTrue($console->has('queue:failed'));
        self::assertTrue($console->has('queue:retry'));
        self::assertTrue($console->has('queue:flush'));
        self::assertTrue($console->has('existing'));
    }

    #[Test]
    public function workerOptionsFromArrayValidatesAndParsesValues(): void
    {
        $options = WorkerOptions::fromArray([
            'max_jobs' => '10',
            'max_time' => '1.5',
            'memory_limit_bytes' => 1024,
            'sleep_seconds' => 0,
            'visibility_timeout' => '15',
            'stop_when_empty' => true,
        ]);

        self::assertSame(10, $options->maxJobs);
        self::assertSame(1.5, $options->maxTime);
        self::assertSame(1024, $options->memoryLimitBytes);
        self::assertSame(0.0, $options->sleepSeconds);
        self::assertSame(15, $options->visibilityTimeout);
        self::assertTrue($options->stopWhenEmpty);
    }
}
