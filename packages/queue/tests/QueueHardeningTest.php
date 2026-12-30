<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Log\AbstractLogger;
use Renesans\Coroutine\Exception\TimeoutException;
use Renesans\Queue\Exception\JobHandlerNotFoundException;
use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\InMemoryQueueDriver;
use Renesans\Queue\JobResult;
use Renesans\Queue\JobStatus;
use Renesans\Queue\Queue;
use Renesans\Queue\QueueManager;
use Renesans\Queue\QueueMessage;
use Renesans\Queue\QueueOptions;
use Renesans\Queue\Tests\Support\FakeClock;
use Renesans\Queue\Tests\Support\NoopHandler;
use Renesans\Queue\Tests\Support\SpyQueueDriver;
use Renesans\Queue\Worker;
use Renesans\Queue\WorkerOptions;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class QueueHardeningTest extends QueueTestCase
{
    #[Test]
    public function workerRecoversFromReserveErrors(): void
    {
        $clock = new FakeClock(1000);
        $inner = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $driver = new SpyQueueDriver($inner);
        $driver->reserveFailures = 1;
        $registry = new HandlerRegistry();
        $handled = 0;
        $registry->register('ok.job', static function () use (&$handled): void {
            $handled++;
        });
        $queue = new Queue($inner, $registry, null, null, $clock);
        $queue->push('ok.job');
        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $worker = new Worker($driver, $registry, null, $logger, $clock, new WorkerOptions(sleepSeconds: 0.0));

        $count = $this->runCoroutine(static fn (): int => $worker->run('default', 1));

        self::assertSame(1, $count);
        self::assertSame(1, $handled);
        self::assertContains('Queue job reservation failed', $logger->messages);
        self::assertSame(0, $inner->size('default'));
    }

    #[Test]
    public function messageTimeoutInterruptsFutureHandler(): void
    {
        $clock = new FakeClock(1000);
        $driver = new InMemoryQueueDriver(new QueueOptions(maxAttempts: 1), $clock);
        $registry = new HandlerRegistry();
        $registry->register('slow.job', static function () {
            return async(static function (): void {
                delay(0.3);
            });
        });
        $queue = new Queue($driver, $registry, new QueueOptions(maxAttempts: 1), null, $clock);
        $queue->push('slow.job', [], 'default', 0, null, 0.05);
        $results = [];
        $worker = new Worker(
            $driver,
            $registry,
            new QueueOptions(maxAttempts: 1),
            null,
            $clock,
            null,
            null,
            static function (JobResult $result) use (&$results): void {
                $results[] = $result;
            },
        );
        $started = hrtime(true);

        $this->runCoroutine(static fn (): int => $worker->run('default', 1));

        $elapsed = (hrtime(true) - $started) / 1_000_000_000;
        self::assertSame(JobStatus::DeadLetter, $results[0]->status);
        self::assertSame(TimeoutException::class, $results[0]->errorClass);
        self::assertLessThan(0.25, $elapsed);
        self::assertCount(1, $driver->failedJobs('default'));
    }

    #[Test]
    public function uniqueIdDeduplicatesQueuedJobsUntilCompletion(): void
    {
        $clock = new FakeClock(1000);
        $driver = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $registry = new HandlerRegistry();
        $registry->register('unique.job', static function (): void {
        });
        $queue = new Queue($driver, $registry, null, null, $clock);

        $firstId = $queue->push('unique.job', [], 'default', 0, null, null, 'same-key');
        $secondId = $queue->push('unique.job', [], 'default', 0, null, null, 'same-key');
        self::assertSame($firstId, $secondId);
        self::assertSame(1, $driver->size('default'));

        $reserved = $driver->reserve('default', 1000, 30);
        self::assertNotNull($reserved);
        $driver->ack($reserved->message);
        $thirdId = $queue->push('unique.job', [], 'default', 0, null, null, 'same-key');
        self::assertNotSame($firstId, $thirdId);
        self::assertSame(1, $driver->size('default'));
    }

    #[Test]
    public function managerPassesConnectionOptionsAndDisablesClassInstantiationByDefault(): void
    {
        $clock = new FakeClock(1000);
        $manager = QueueManager::fromConfig([
            'default' => 'memory',
            'options' => ['max_attempts' => 2, 'visibility_timeout' => 10],
            'connections' => [
                'memory' => [
                    'driver' => 'memory',
                    'options' => ['max_attempts' => 5, 'visibility_timeout' => 20],
                ],
            ],
        ], clock: $clock);

        $queue = $manager->queue();
        self::assertSame(5, $queue->options()->maxAttempts);
        self::assertSame(20, $queue->options()->visibilityTimeout);
        $queue->push('job.handler');
        $reserved = $queue->driver()->reserve('default', 1000, 30);
        self::assertNotNull($reserved);
        self::assertSame(5, $reserved->message->maxAttempts);

        $registry = $queue->resolver();
        self::assertInstanceOf(HandlerRegistry::class, $registry);
        try {
            $registry->resolve(NoopHandler::class);
            self::fail('Automatic class instantiation must be disabled by default');
        } catch (JobHandlerNotFoundException) {
            self::addToAssertionCount(1);
        }
    }
}
