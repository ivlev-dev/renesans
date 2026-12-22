<?php

declare(strict_types=1);

namespace Renesans\Scheduler\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Bindings\Console\ConsoleKernel;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Bindings\Scheduler\Command\ScheduleListCommand;
use Renesans\Bindings\Scheduler\Command\ScheduleRunCommand;
use Renesans\Bindings\Scheduler\Command\ScheduleWorkCommand;
use Renesans\Scheduler\Exception\InvalidSchedulerException;
use Renesans\Scheduler\InMemorySchedulerStore;
use Renesans\Scheduler\JobInterface;
use Renesans\Scheduler\RedisSchedulerStore;
use Renesans\Scheduler\Scheduler;
use Renesans\Bindings\Scheduler\SchedulerServiceProvider;
use Renesans\Scheduler\TaskStatus;
use Throwable;

final class SchedulerServiceProviderTest extends TestCase
{
    private EventLoop $loop;

    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (is_dir($path)) {
                @rmdir($path);
            }
        }

        $this->paths = [];
        Loop::reset();
    }

    private function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-scheduler-provider-' . bin2hex(random_bytes(8));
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
        $app->register(new SchedulerServiceProvider());
        $app->boot();

        return $app;
    }

    #[Test]
    public function registersSchedulerFromConfigWithCallableAndServiceHandlers(): void
    {
        $calls = 0;
        $job = new class () implements JobInterface {
            public int $calls = 0;

            public function handle(): void
            {
                $this->calls++;
            }
        };

        $app = new Application($this->tempDirectory(), new Config([
            'scheduler' => [
                'timezone' => 'Europe/Moscow',
                'tasks' => [
                    [
                        'name' => 'closure-task',
                        'expression' => '* * * * *',
                        'handler' => static function () use (&$calls): void {
                            $calls++;
                        },
                    ],
                    [
                        'name' => 'service-task',
                        'cron' => '* * * * *',
                        'handler' => 'scheduler.test.job',
                        'timezone' => 'UTC',
                        'without_overlapping' => true,
                        'lock_ttl_seconds' => 120,
                    ],
                ],
            ],
        ]), new Env());
        $app->getContainer()->value('scheduler.test.job', $job);
        $app->register(new SchedulerServiceProvider());
        $app->boot();

        $scheduler = $app->get(Scheduler::class);
        self::assertInstanceOf(Scheduler::class, $scheduler);
        self::assertSame($scheduler, $app->get(Scheduler::class));
        self::assertInstanceOf(InMemorySchedulerStore::class, $scheduler->store());
        self::assertCount(2, $scheduler->tasks());

        $closureTask = $scheduler->getTask('closure-task');
        self::assertNotNull($closureTask);
        self::assertSame('Europe/Moscow', $closureTask->timezone);
        self::assertFalse($closureTask->withoutOverlapping);
        self::assertSame(300, $closureTask->lockTtlSeconds);

        $serviceTask = $scheduler->getTask('service-task');
        self::assertNotNull($serviceTask);
        self::assertSame('UTC', $serviceTask->timezone);
        self::assertTrue($serviceTask->withoutOverlapping);
        self::assertSame(120, $serviceTask->lockTtlSeconds);

        $timestamp = (new \DateTimeImmutable('2025-06-15 10:00:00', new \DateTimeZone('UTC')))->getTimestamp();
        $results = $scheduler->runDue($timestamp);

        self::assertCount(2, $results);
        self::assertTrue($results[0]->isSuccess());
        self::assertTrue($results[1]->isSuccess());
        self::assertSame(1, $calls);
        self::assertSame(1, $job->calls);
    }

    #[Test]
    public function registersDefaultsAndConsoleCommandsWithoutDuplicates(): void
    {
        $app = $this->app([
            'console' => [
                'commands' => [ScheduleRunCommand::class],
            ],
        ]);
        $scheduler = $app->get(Scheduler::class);
        self::assertInstanceOf(Scheduler::class, $scheduler);
        self::assertInstanceOf(InMemorySchedulerStore::class, $scheduler->store());

        $task = $scheduler->add('late', '* * * * *', static function (): void {
        });
        self::assertSame('UTC', $task->timezone);

        $commands = $app->getConfig()->get('console.commands');
        self::assertIsArray($commands);
        self::assertContains(ScheduleRunCommand::class, $commands);
        self::assertContains(ScheduleWorkCommand::class, $commands);
        self::assertContains(ScheduleListCommand::class, $commands);
        self::assertSame(1, count(array_filter($commands, static fn (mixed $entry): bool => $entry === ScheduleRunCommand::class)));

        $console = (new ConsoleKernel($app))->getConsole();
        self::assertTrue($console->has('schedule:run'));
        self::assertTrue($console->has('schedule:work'));
        self::assertTrue($console->has('schedule:list'));
    }

    #[Test]
    public function supportsStoreInstanceAndTasksFactory(): void
    {
        $store = new InMemorySchedulerStore();
        $job = new class () implements JobInterface {
            public int $calls = 0;

            public function handle(): void
            {
                $this->calls++;
            }
        };

        $app = $this->app([
            'scheduler' => [
                'store' => $store,
                'tasks' => static function () use ($job): array {
                    return [
                        [
                            'name' => 'factory-task',
                            'expression' => '* * * * *',
                            'handler' => $job,
                        ],
                    ];
                },
            ],
        ]);

        $scheduler = $app->get(Scheduler::class);
        self::assertInstanceOf(Scheduler::class, $scheduler);
        self::assertSame($store, $scheduler->store());
        self::assertNotNull($scheduler->getTask('factory-task'));

        $timestamp = (new \DateTimeImmutable('2025-06-15 10:00:00', new \DateTimeZone('UTC')))->getTimestamp();
        $results = $scheduler->runDue($timestamp);
        self::assertCount(1, $results);
        self::assertSame(TaskStatus::Success, $results[0]->status);
        self::assertSame(1, $job->calls);
    }

    #[Test]
    public function resolvesRedisStoreFromRegisteredClient(): void
    {
        $client = new RedisClient(RedisOptions::fromArray([
            'host' => '127.0.0.1',
            'port' => 1,
            'connect_timeout' => 0.1,
        ]), null, $this->loop);

        try {
            $app = new Application($this->tempDirectory(), new Config([
                'scheduler' => [
                    'store' => [
                        'driver' => 'redis',
                        'client' => RedisClient::class,
                        'prefix' => 'custom:scheduler:',
                    ],
                ],
            ]), new Env());
            $app->getContainer()->value(RedisClient::class, $client);
            $app->register(new SchedulerServiceProvider());
            $app->boot();

            $scheduler = $app->get(Scheduler::class);
            self::assertInstanceOf(Scheduler::class, $scheduler);
            $store = $scheduler->store();
            self::assertInstanceOf(RedisSchedulerStore::class, $store);
            self::assertSame('custom:scheduler:', $store->keyPrefix());
        } finally {
            try {
                $client->close();
            } catch (Throwable) {
            }
        }
    }

    #[Test]
    public function rejectsInvalidConfiguration(): void
    {
        $invalidConfigs = [
            ['scheduler' => 'invalid'],
            ['scheduler' => ['timezone' => 'Not/A_Zone']],
            ['scheduler' => ['timezone' => '']],
            ['scheduler' => ['store' => 'unknown']],
            ['scheduler' => ['store' => ['driver' => 'unknown']]],
            ['scheduler' => ['store' => 'redis', 'prefix' => '']],
            ['scheduler' => ['store' => 'redis']],
            ['scheduler' => ['tasks' => 'invalid']],
            ['scheduler' => ['tasks' => static fn (): string => 'invalid']],
            ['scheduler' => ['tasks' => [['name' => 'missing-expression', 'handler' => static fn (): null => null]]]],
            ['scheduler' => ['tasks' => [['name' => 'bad-cron', 'expression' => 'not cron', 'handler' => static fn (): null => null]]]],
            ['scheduler' => ['tasks' => [['name' => 'missing-handler', 'expression' => '* * * * *']]]],
            ['scheduler' => ['tasks' => [['name' => 'bad-handler', 'expression' => '* * * * *', 'handler' => 123]]]],
            ['scheduler' => ['tasks' => [['name' => 'bad-tz', 'expression' => '* * * * *', 'timezone' => 'No/Zone', 'handler' => static fn (): null => null]]]],
            ['scheduler' => ['tasks' => [['name' => 'bad-flag', 'expression' => '* * * * *', 'handler' => static fn (): null => null, 'without_overlapping' => 'yes']]]],
            ['scheduler' => ['tasks' => [['name' => 'bad-ttl', 'expression' => '* * * * *', 'handler' => static fn (): null => null, 'lock_ttl_seconds' => 0]]]],
            ['scheduler' => ['tasks' => [
                ['name' => 'dup', 'expression' => '* * * * *', 'handler' => static fn (): null => null],
                ['name' => 'dup', 'expression' => '* * * * *', 'handler' => static fn (): null => null],
            ]]],
        ];

        foreach ($invalidConfigs as $config) {
            $app = new Application($this->tempDirectory(), new Config($config), new Env());
            $app->register(new SchedulerServiceProvider());

            try {
                $app->boot();
                $app->get(Scheduler::class);
                self::fail('Expected InvalidSchedulerException for invalid scheduler configuration');
            } catch (InvalidSchedulerException) {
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
