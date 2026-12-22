<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Bindings\Console\ConsoleKernel;
use Renesans\Console\Output;
use Renesans\Queue\InMemoryQueueDriver;
use Renesans\Queue\QueueManager;
use Renesans\Bindings\Queue\QueueServiceProvider;

final class QueueCommandTest extends QueueTestCase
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
        $path = sys_get_temp_dir() . '/renesans-queue-command-' . bin2hex(random_bytes(8));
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

    private function makeApp(): Application
    {
        $app = new Application($this->tempDirectory(), new Config([
            'queue' => [
                'connections' => [
                    'default' => ['driver' => 'memory'],
                ],
            ],
        ]), new Env());
        $app->register(new QueueServiceProvider());
        $app->boot();

        return $app;
    }

    /**
     * @param list<string> $argv
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runCommand(Application $app, array $argv): array
    {
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        try {
            $kernel = new ConsoleKernel($app);
            $code = $kernel->run($argv, new Output($stdout, $stderr));
            rewind($stdout);
            rewind($stderr);

            return [
                'code' => $code,
                'stdout' => (string) stream_get_contents($stdout),
                'stderr' => (string) stream_get_contents($stderr),
            ];
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }

    #[Test]
    public function workOnceProcessesSingleJobAndExits(): void
    {
        $app = $this->makeApp();
        $manager = $app->get(QueueManager::class);
        self::assertInstanceOf(QueueManager::class, $manager);
        $registry = $app->get(\Renesans\Queue\HandlerRegistry::class);
        self::assertInstanceOf(\Renesans\Queue\HandlerRegistry::class, $registry);

        $calls = 0;
        $registry->register('test.job', static function () use (&$calls): void {
            $calls++;
        });
        $manager->push('test.job', ['n' => 1]);
        $manager->push('test.job', ['n' => 2]);
        $driver = $manager->connection('default');
        self::assertInstanceOf(InMemoryQueueDriver::class, $driver);

        $result = $this->runCommand($app, ['bin/console', 'queue:work', '--once']);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertSame(1, $calls);
        self::assertStringContainsString('Processed 1 job(s)', $result['stdout']);
        self::assertSame(1, $driver->size('default'));
    }

    #[Test]
    public function workStopWhenEmptyProcessesAllJobs(): void
    {
        $app = $this->makeApp();
        $manager = $app->get(QueueManager::class);
        self::assertInstanceOf(QueueManager::class, $manager);
        $registry = $app->get(\Renesans\Queue\HandlerRegistry::class);
        self::assertInstanceOf(\Renesans\Queue\HandlerRegistry::class, $registry);

        $calls = 0;
        $registry->register('test.job', static function () use (&$calls): void {
            $calls++;
        });
        $manager->push('test.job');
        $manager->push('test.job');
        $manager->push('test.job');
        $driver = $manager->connection('default');
        self::assertInstanceOf(InMemoryQueueDriver::class, $driver);

        $result = $this->runCommand($app, ['bin/console', 'queue:work', '--stop-when-empty', '--sleep=0']);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertSame(3, $calls);
        self::assertStringContainsString('stop reason: empty', $result['stdout']);
        self::assertSame(0, $driver->size('default'));
    }

    #[Test]
    public function workMaxJobsStopsAfterConfiguredLimit(): void
    {
        $app = $this->makeApp();
        $manager = $app->get(QueueManager::class);
        self::assertInstanceOf(QueueManager::class, $manager);
        $registry = $app->get(\Renesans\Queue\HandlerRegistry::class);
        self::assertInstanceOf(\Renesans\Queue\HandlerRegistry::class, $registry);

        $calls = 0;
        $registry->register('test.job', static function () use (&$calls): void {
            $calls++;
        });
        $manager->push('test.job');
        $manager->push('test.job');
        $manager->push('test.job');
        $driver = $manager->connection('default');
        self::assertInstanceOf(InMemoryQueueDriver::class, $driver);

        $result = $this->runCommand($app, ['bin/console', 'queue:work', '--max-jobs=2']);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertSame(2, $calls);
        self::assertStringContainsString('stop reason: max_jobs', $result['stdout']);
        self::assertSame(1, $driver->size('default'));
    }

    #[Test]
    public function workStopsGracefullyAfterCurrentJobOnSigterm(): void
    {
        if (
            !function_exists('posix_kill')
            || !function_exists('pcntl_signal')
            || !function_exists('pcntl_async_signals')
            || !defined('SIGTERM')
        ) {
            self::markTestSkipped('pcntl/posix signals are not available');
        }

        $app = $this->makeApp();
        $manager = $app->get(QueueManager::class);
        self::assertInstanceOf(QueueManager::class, $manager);
        $registry = $app->get(\Renesans\Queue\HandlerRegistry::class);
        self::assertInstanceOf(\Renesans\Queue\HandlerRegistry::class, $registry);

        $calls = 0;
        $registry->register('signal.job', static function () use (&$calls): void {
            $calls++;

            if ($calls === 1) {
                $pid = getmypid();
                self::assertNotFalse($pid);
                posix_kill($pid, SIGTERM);
            }
        });
        $manager->push('signal.job');
        $manager->push('signal.job');
        $driver = $manager->connection('default');
        self::assertInstanceOf(InMemoryQueueDriver::class, $driver);

        $result = $this->runCommand($app, ['bin/console', 'queue:work', '--sleep=0.01']);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertSame(1, $calls);
        self::assertStringContainsString('stop reason: stopped', $result['stdout']);
        self::assertSame(1, $driver->size('default'));
    }

    #[Test]
    public function workRejectsInvalidOptions(): void
    {
        $result = $this->runCommand($this->makeApp(), ['bin/console', 'queue:work', '--max-jobs=abc']);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('Option --max-jobs must be an integer', $result['stderr']);
    }

    #[Test]
    public function failedListsDeadLetterJobs(): void
    {
        $app = $this->makeApp();
        $failedId = $this->deadLetterOne($app, 'failing.job', 'boom');

        $result = $this->runCommand($app, ['bin/console', 'queue:failed']);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertStringContainsString($failedId, $result['stdout']);
        self::assertStringContainsString('failing.job', $result['stdout']);
        self::assertStringContainsString('1/3', $result['stdout']);
        self::assertStringContainsString('boom', $result['stdout']);
    }

    #[Test]
    public function failedReportsWhenEmpty(): void
    {
        $result = $this->runCommand($this->makeApp(), ['bin/console', 'queue:failed']);

        self::assertSame(0, $result['code']);
        self::assertStringContainsString('No failed jobs.', $result['stdout']);
    }

    #[Test]
    public function retryByIdMovesFailedJobBackToQueue(): void
    {
        $app = $this->makeApp();
        $manager = $app->get(QueueManager::class);
        self::assertInstanceOf(QueueManager::class, $manager);
        $failedId = $this->deadLetterOne($app, 'retry.job', 'boom');
        $driver = $manager->connection('default');
        self::assertInstanceOf(InMemoryQueueDriver::class, $driver);

        $result = $this->runCommand($app, ['bin/console', 'queue:retry', $failedId]);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertStringContainsString('Retried 1 failed job(s).', $result['stdout']);
        self::assertSame([], $driver->failedJobs('default'));
        self::assertSame(1, $driver->size('default'));
        $reserved = $driver->reserve('default', $manager->queue()->clock()->now() + 1, 30);
        self::assertNotNull($reserved);
        self::assertSame($failedId, $reserved->message->id);
        self::assertSame('retry.job', $reserved->message->jobClass);
        self::assertSame(1, $reserved->message->attempts);
        self::assertSame(3, $reserved->message->maxAttempts);
    }

    #[Test]
    public function retryAllMovesAllFailedJobsBackToQueue(): void
    {
        $app = $this->makeApp();
        $manager = $app->get(QueueManager::class);
        self::assertInstanceOf(QueueManager::class, $manager);
        $this->deadLetterOne($app, 'retry.one', 'one');
        $this->deadLetterOne($app, 'retry.two', 'two');
        $driver = $manager->connection('default');
        self::assertInstanceOf(InMemoryQueueDriver::class, $driver);

        $result = $this->runCommand($app, ['bin/console', 'queue:retry', 'all']);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertStringContainsString('Retried 2 failed job(s).', $result['stdout']);
        self::assertSame([], $driver->failedJobs('default'));
        self::assertSame(2, $driver->size('default'));
    }

    #[Test]
    public function retryByIdReportsMissingFailedJob(): void
    {
        $result = $this->runCommand($this->makeApp(), ['bin/console', 'queue:retry', 'missing-id']);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('was not found', $result['stderr']);
    }

    #[Test]
    public function flushRemovesAllFailedJobs(): void
    {
        $app = $this->makeApp();
        $manager = $app->get(QueueManager::class);
        self::assertInstanceOf(QueueManager::class, $manager);
        $this->deadLetterOne($app, 'flush.one', 'one');
        $this->deadLetterOne($app, 'flush.two', 'two');
        $driver = $manager->connection('default');
        self::assertInstanceOf(InMemoryQueueDriver::class, $driver);

        $result = $this->runCommand($app, ['bin/console', 'queue:flush']);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertStringContainsString('Removed 2 failed job(s).', $result['stdout']);
        self::assertSame([], $driver->failedJobs('default'));
    }

    private function deadLetterOne(Application $app, string $jobClass, string $message): string
    {
        $manager = $app->get(QueueManager::class);
        self::assertInstanceOf(QueueManager::class, $manager);
        $driver = $manager->connection('default');
        self::assertInstanceOf(InMemoryQueueDriver::class, $driver);
        $id = $manager->push($jobClass, ['payload' => $message]);
        $now = $manager->queue()->clock()->now() + 1;
        $reserved = $driver->reserve('default', $now, 30);
        self::assertNotNull($reserved);
        $driver->fail($reserved->message, $now, \RuntimeException::class, $message);

        return $id;
    }
}
