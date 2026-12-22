<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Queue\DefaultJobSerializer;
use Renesans\Queue\Exception\InvalidJobException;
use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\InMemoryQueueDriver;
use Renesans\Queue\Queue;
use Renesans\Queue\QueueManager;
use Renesans\Queue\QueueOptions;
use Renesans\Queue\Tests\Support\FakeClock;
use Renesans\Queue\Tests\Support\TestJob;
use Renesans\Queue\Exception\QueueException;
use Renesans\Queue\JobHandlerInterface;
use Renesans\Queue\JobHandlerResolverInterface;

final class QueueTest extends QueueTestCase
{
    #[Test]
    public function pushesClassJobsWithQueueDelayAndAttempts(): void
    {
        $clock = new FakeClock(1000);
        $driver = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $registry = new HandlerRegistry();
        $queue = new Queue($driver, $registry, new QueueOptions(defaultQueue: 'emails', maxAttempts: 4), null, $clock);

        $id = $queue->push('mail.send', ['to' => 'user@example.com'], 'emails', 15, 2);

        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $id);
        self::assertSame(1, $queue->size('emails'));
        self::assertNull($driver->reserve('emails', 1014, 30));

        $reserved = $driver->reserve('emails', 1015, 30);
        self::assertNotNull($reserved);
        self::assertSame($id, $reserved->message->id);
        self::assertSame('mail.send', $reserved->message->jobClass);
        self::assertSame(['to' => 'user@example.com'], $reserved->message->payload);
        self::assertSame(2, $reserved->message->maxAttempts);
        self::assertSame(1015, $reserved->message->availableAt);
        self::assertSame(1000, $reserved->message->createdAt);
        self::assertSame(1, $reserved->attempts);
    }

    #[Test]
    public function usesOptionDefaultsWhenQueueNameIsEmpty(): void
    {
        $clock = new FakeClock(1000);
        $driver = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $queue = new Queue($driver, new HandlerRegistry(), new QueueOptions(defaultQueue: 'defaults', maxAttempts: 5), null, $clock);

        $queue->push('test.job', [], '');

        $reserved = $driver->reserve('defaults', 1000, 30);
        self::assertNotNull($reserved);
        self::assertSame(5, $reserved->message->maxAttempts);
        self::assertSame(1000, $reserved->message->availableAt);
    }

    #[Test]
    public function dispatchesJobInterfaceUsingItsPayloadAndQueueOverride(): void
    {
        $clock = new FakeClock(1000);
        $driver = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $registry = new HandlerRegistry();
        $queue = new Queue($driver, $registry, null, null, $clock);

        $id = $queue->dispatch(new TestJob(['name' => 'dispatched']), 'custom');

        $reserved = $driver->reserve('custom', 1000, 30);
        self::assertNotNull($reserved);
        self::assertSame($id, $reserved->message->id);
        self::assertSame(TestJob::class, $reserved->message->jobClass);
        self::assertSame(['name' => 'dispatched'], $reserved->message->payload);
    }

    #[Test]
    public function pushesRegisteredCallableByIdentifierWithoutSerializingClosure(): void
    {
        $clock = new FakeClock(1000);
        $driver = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $registry = new HandlerRegistry();
        $handler = static function (array $payload): void {
        };
        $registry->register('callable.handler', $handler, 'Callable label');
        $queue = new Queue($driver, $registry, null, null, $clock);

        $queue->push($handler, ['arg' => 'value']);

        $reserved = $driver->reserve('default', 1000, 30);
        self::assertNotNull($reserved);
        self::assertSame('callable.handler', $reserved->message->jobClass);
        self::assertSame(['arg' => 'value'], $reserved->message->payload);
    }

    #[Test]
    public function rejectsUnregisteredCallableAndCustomResolvers(): void
    {
        $registry = new HandlerRegistry();
        $queue = new Queue(new InMemoryQueueDriver(), $registry);

        try {
            $queue->push(static function (): void {
            });
            self::fail('Expected InvalidJobException');
        } catch (InvalidJobException) {
            self::addToAssertionCount(1);
        }

        $resolver = new class () implements JobHandlerResolverInterface {
            public function resolve(string $jobClass): JobHandlerInterface|callable
            {
                return static function (): void {
                };
            }
        };
        $customQueue = new Queue(new InMemoryQueueDriver(), $resolver);

        $this->expectException(InvalidJobException::class);
        $customQueue->push(static function (): void {
        });
    }

    #[Test]
    public function validatesPushArgumentsAndPayloadEncodability(): void
    {
        $driver = new InMemoryQueueDriver();
        $queue = new Queue($driver, new HandlerRegistry());
        $cases = [
            static fn (): string => $queue->push(''),
            static fn (): string => $queue->push('job', [], 'default', -1),
            static fn (): string => $queue->push('job', [], 'default', 0, 0),
            static fn (): string => $queue->push('job', [], '   '),
            static fn (): string => $queue->push('job', ['bad' => NAN]),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected InvalidJobException');
            } catch (InvalidJobException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame(0, $driver->size('default'));
    }

    #[Test]
    public function optionsComputeBackoffAndDeadLetterQueueNames(): void
    {
        $options = new QueueOptions(
            defaultQueue: 'default',
            maxAttempts: 3,
            retryBackoff: 2,
            retryBackoffMultiplier: 3.0,
            maxRetryBackoff: 20,
            visibilityTimeout: 30,
            deadLetterQueueSuffix: 'failed',
            reserveTimeout: 10,
        );

        self::assertSame(2, $options->retryBackoffFor(1));
        self::assertSame(6, $options->retryBackoffFor(2));
        self::assertSame(18, $options->retryBackoffFor(3));
        self::assertSame(20, $options->retryBackoffFor(10));
        self::assertSame('emails:failed', $options->deadLetterQueue('emails'));
        self::assertSame('emails:failed', $options->deadLetterQueue('emails:failed'));
        self::assertSame('emails', $options->originalQueue('emails:failed'));
        self::assertSame('emails', $options->originalQueue('emails'));

        $fromArray = QueueOptions::fromArray([
            'default_queue' => 'jobs',
            'max_attempts' => '4',
            'retry_backoff' => 5,
            'retry_backoff_multiplier' => 1.5,
            'max_retry_backoff' => 100,
            'visibility_timeout' => 45,
            'dead_letter_queue_suffix' => 'dead',
            'reserve_timeout' => 12,
        ]);

        self::assertSame('jobs', $fromArray->defaultQueue);
        self::assertSame(4, $fromArray->maxAttempts);
        self::assertSame(5, $fromArray->retryBackoff);
        self::assertSame(1.5, $fromArray->retryBackoffMultiplier);
        self::assertSame(100, $fromArray->maxRetryBackoff);
        self::assertSame(45, $fromArray->visibilityTimeout);
        self::assertSame('dead', $fromArray->deadLetterQueueSuffix);
        self::assertSame(12, $fromArray->reserveTimeout);
    }

    #[Test]
    public function managerResolvesDriversLazilyAndProvidesFacade(): void
    {
        $clock = new FakeClock(1000);
        $memory = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $created = 0;
        $manager = new QueueManager(
            drivers: [
                'memory' => $memory,
                'lazy' => static function () use (&$created): InMemoryQueueDriver {
                    $created++;

                    return new InMemoryQueueDriver(new QueueOptions(), new FakeClock(1000));
                },
            ],
            options: new QueueOptions(defaultQueue: 'emails'),
            resolver: new HandlerRegistry(),
            clock: $clock,
            defaultDriver: 'memory',
        );

        self::assertSame($memory, $manager->connection());
        self::assertSame($memory, $manager->connection('memory'));
        self::assertSame(0, $created);
        self::assertInstanceOf(InMemoryQueueDriver::class, $manager->connection('lazy'));
        self::assertSame(1, $created);
        self::assertInstanceOf(InMemoryQueueDriver::class, $manager->connection('lazy'));
        self::assertSame(1, $created);

        $id = $manager->push('job.handler', ['value' => 7], 'default', 0, 2);
        self::assertSame(1, $manager->size('default'));
        $reserved = $memory->reserve('default', 1000, 30);
        self::assertNotNull($reserved);
        self::assertSame($id, $reserved->message->id);

        $manager->clear('default', 'memory');
        self::assertSame(0, $manager->size('default'));
    }

    #[Test]
    public function managerThrowsForUnknownOrMissingDrivers(): void
    {
        $manager = new QueueManager(drivers: []);

        try {
            $manager->connection();
            self::fail('Expected QueueException');
        } catch (QueueException) {
            self::addToAssertionCount(1);
        }

        $manager->register('memory', new InMemoryQueueDriver());

        $this->expectException(QueueException::class);
        $manager->connection('missing');
    }

    #[Test]
    public function managerBuildsDriversFromConfig(): void
    {
        $clock = new FakeClock(1000);
        $manager = QueueManager::fromConfig([
            'default' => 'memory',
            'options' => [
                'default_queue' => 'configured',
                'max_attempts' => 2,
            ],
            'connections' => [
                'memory' => [
                    'driver' => 'memory',
                ],
            ],
        ], resolver: new HandlerRegistry(), clock: $clock);

        self::assertInstanceOf(InMemoryQueueDriver::class, $manager->connection());
        $manager->push('job.handler', ['x' => 1]);

        $reserved = $manager->connection()->reserve('default', 1000, 30);
        self::assertNotNull($reserved);
        self::assertSame(2, $reserved->message->maxAttempts);

        $this->expectException(QueueException::class);
        QueueManager::fromConfig([
            'connections' => [
                'bad' => ['driver' => 'unknown'],
            ],
        ]);
    }

    #[Test]
    public function managerConfigRejectsInvalidDefinitions(): void
    {
        $cases = [
            static fn (): QueueManager => QueueManager::fromConfig(['options' => 'nope']),
            static fn (): QueueManager => QueueManager::fromConfig(['connections' => 'nope']),
            static fn (): QueueManager => QueueManager::fromConfig([
                'connections' => ['redis' => ['driver' => 'redis']],
            ]),
            static fn (): QueueManager => QueueManager::fromConfig([
                'connections' => ['database' => ['driver' => 'database']],
            ]),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected QueueException');
            } catch (QueueException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function defaultSerializerIsExposedByQueue(): void
    {
        $queue = new Queue(new InMemoryQueueDriver(), new HandlerRegistry());

        self::assertInstanceOf(DefaultJobSerializer::class, $queue->serializer());
        self::assertInstanceOf(HandlerRegistry::class, $queue->resolver());
        self::assertInstanceOf(InMemoryQueueDriver::class, $queue->driver());
        self::assertInstanceOf(QueueOptions::class, $queue->options());
    }
}
