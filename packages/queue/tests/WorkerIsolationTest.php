<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use JsonException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Renesans\Queue\Exception\QueueException;
use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\InMemoryQueueDriver;
use Renesans\Queue\IsolatedJobHandlerInterface;
use Renesans\Queue\JobResult;
use Renesans\Queue\JobStatus;
use Renesans\Queue\Queue;
use Renesans\Queue\QueueMessage;
use Renesans\Queue\QueueOptions;
use Renesans\Queue\Tests\Support\FakeClock;
use Renesans\Queue\Tests\Support\SpyQueueDriver;
use Renesans\Queue\Worker;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class WorkerIsolationTest extends QueueTestCase
{
    #[Test]
    public function registryTracksIsolatedHandlers(): void
    {
        $registry = new HandlerRegistry();
        $registry->register('inline.job', static function (): void {
        });
        $registry->register('isolated.job', static function (): void {
        }, 'Isolated', true);

        self::assertFalse($registry->isIsolated('inline.job'));
        self::assertTrue($registry->isIsolated('isolated.job'));
        self::assertFalse($registry->isIsolated('missing.job'));
    }

    #[Test]
    public function isolatedBlockingHandlerKeepsLeaseBeyondVisibilityTimeout(): void
    {
        $directory = sys_get_temp_dir() . '/renesans-queue-isolation-' . bin2hex(random_bytes(8));
        mkdir($directory, 0777, true);
        $startedFile = $directory . '/started';
        $releaseFile = $directory . '/release';

        try {
            $clock = new FakeClock(1000);
            $options = new QueueOptions(visibilityTimeout: 1);
            $driver = new SpyQueueDriver(new InMemoryQueueDriver($options, $clock));
            $registry = new HandlerRegistry();
            $registry->register('blocking.job', static function () use ($startedFile, $releaseFile): void {
                file_put_contents($startedFile, '1');
                $deadline = microtime(true) + 5.0;
                clearstatcache(true, $releaseFile);

                while (!file_exists($releaseFile) && microtime(true) < $deadline) {
                    clearstatcache(true, $releaseFile);
                }
            }, 'Blocking', isolated: true);
            $queue = new Queue($driver, $registry, $options, null, $clock);
            $queue->push('blocking.job');
            $processed = [];
            $failed = [];
            $worker = new Worker(
                $driver,
                $registry,
                $options,
                new NullLogger(),
                $clock,
                null,
                static function (JobResult $result) use (&$processed): void {
                    $processed[] = $result;
                },
                static function (JobResult $result) use (&$failed): void {
                    $failed[] = $result;
                },
            );

            $outcome = $this->runCoroutine(static function () use (
                $worker,
                $startedFile,
                $releaseFile,
                $clock,
                $driver,
            ): array {
                $future = async(static fn (): int => $worker->run('default', 1));
                $deadline = microtime(true) + 3.0;
                clearstatcache(true, $startedFile);

                while (!file_exists($startedFile) && microtime(true) < $deadline) {
                    delay(0.005);
                    clearstatcache(true, $startedFile);
                }

                $started = file_exists($startedFile);
                $firstRenewCalls = 0;
                $duplicate = true;

                if ($started) {
                    delay(0.15);
                    $firstRenewCalls = $driver->renewCalls;
                    $clock->advance(5);
                    delay(0.25);
                    $duplicate = $driver->reserve('default', $clock->now(), 1) !== null;
                }

                touch($releaseFile);
                $handled = $future->await();

                return [
                    'started' => $started,
                    'first_renew_calls' => $firstRenewCalls,
                    'renew_calls' => $driver->renewCalls,
                    'duplicate' => $duplicate,
                    'handled' => $handled,
                ];
            });

            self::assertTrue($outcome['started']);
            self::assertGreaterThanOrEqual(1, $outcome['first_renew_calls']);
            self::assertGreaterThanOrEqual(2, $outcome['renew_calls']);
            self::assertFalse($outcome['duplicate']);
            self::assertSame(1, $outcome['handled']);
            self::assertSame(0, $driver->size('default'));
            self::assertSame([], $driver->failedJobs('default'));
            self::assertCount(1, $processed);
            self::assertSame(JobStatus::Done, $processed[0]->status);
            self::assertSame([], $failed);
        } finally {
            @unlink($startedFile);
            @unlink($releaseFile);
            @rmdir($directory);
        }
    }

    #[Test]
    public function isolatedHandlerErrorPreservesClassMessageAndRetryPolicy(): void
    {
        $clock = new FakeClock(1000);
        $options = new QueueOptions(
            maxAttempts: 2,
            retryBackoff: 5,
            visibilityTimeout: 5,
        );
        $driver = new InMemoryQueueDriver($options, $clock);
        $registry = new HandlerRegistry();
        $handler = new class () implements IsolatedJobHandlerInterface {
            public function handle(array $payload, QueueMessage $message): mixed
            {
                throw new \RuntimeException('isolated boom');
            }
        };
        $registry->register('failing.isolated', $handler, 'Failing isolated');
        $queue = new Queue($driver, $registry, $options, null, $clock);
        $queue->push('failing.isolated');
        $failed = [];
        $worker = new Worker(
            $driver,
            $registry,
            $options,
            new NullLogger(),
            $clock,
            null,
            null,
            static function (JobResult $result) use (&$failed): void {
                $failed[] = $result;
            },
        );

        $this->runCoroutine(static fn (): int => $worker->run('default', 1));

        self::assertCount(1, $failed);
        self::assertSame(JobStatus::Released, $failed[0]->status);
        self::assertSame(1, $failed[0]->attempts);
        self::assertSame(\RuntimeException::class, $failed[0]->errorClass);
        self::assertSame('isolated boom', $failed[0]->errorMessage);
        self::assertSame(1, $driver->size('default'));
        self::assertCount(0, $driver->failedJobs('default'));

        $clock->advance(5);
        $this->runCoroutine(static fn (): int => $worker->run('default', 1));

        self::assertCount(2, $failed);
        self::assertSame(JobStatus::DeadLetter, $failed[1]->status);
        self::assertSame(2, $failed[1]->attempts);
        self::assertSame(\RuntimeException::class, $failed[1]->errorClass);
        self::assertSame('isolated boom', $failed[1]->errorMessage);
        self::assertSame(0, $driver->size('default'));
        $failedJobs = $driver->failedJobs('default');
        self::assertCount(1, $failedJobs);
        self::assertSame(\RuntimeException::class, $failedJobs[0]->exceptionClass);
        self::assertSame('isolated boom', $failedJobs[0]->exceptionMessage);
    }

    #[Test]
    public function isolatedHandlerRejectsFutureResult(): void
    {
        $clock = new FakeClock(1000);
        $options = new QueueOptions(maxAttempts: 1);
        $driver = new InMemoryQueueDriver($options, $clock);
        $registry = new HandlerRegistry();
        $registry->register('future.isolated', static function (): mixed {
            return async(static function (): void {
            });
        }, 'Future isolated', isolated: true);
        $queue = new Queue($driver, $registry, $options, null, $clock);
        $queue->push('future.isolated');
        $failed = [];
        $worker = new Worker(
            $driver,
            $registry,
            $options,
            new NullLogger(),
            $clock,
            null,
            null,
            static function (JobResult $result) use (&$failed): void {
                $failed[] = $result;
            },
        );

        $this->runCoroutine(static fn (): int => $worker->run('default', 1));

        self::assertCount(1, $failed);
        self::assertSame(JobStatus::DeadLetter, $failed[0]->status);
        self::assertSame(QueueException::class, $failed[0]->errorClass);
        self::assertStringContainsString('Future', (string) $failed[0]->errorMessage);
        self::assertSame(0, $driver->size('default'));
    }

    #[Test]
    public function fallsBackToInlineExecutionWithWarningWhenPcntlIsUnavailable(): void
    {
        $autoload = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $script = <<<PHP
if (function_exists('pcntl_fork')) {
    echo '{"pcntl":true}';
    exit(0);
}
require {$autoload};
\\Renesans\\EventLoop\\Loop::set(new \\Renesans\\EventLoop\\EventLoop());
\$logger = new class () extends \\Psr\\Log\\AbstractLogger {
    /** @var list<string> */
    public array \$warnings = [];
    public function log(mixed \$level, string|\\Stringable \$message, array \$context = []): void {
        if (\$level === 'warning') {
            \$this->warnings[] = (string) \$message;
        }
    }
};
\$count = 0;
\$registry = new \\Renesans\\Queue\\HandlerRegistry();
\$registry->register('fallback.job', static function () use (&\$count): void {
    \$count++;
}, 'Fallback', true);
\$clock = new class () implements \\Renesans\\Queue\\ClockInterface {
    public function now(): int {
        return 1000;
    }
};
\$options = new \\Renesans\\Queue\\QueueOptions(visibilityTimeout: 1);
\$driver = new \\Renesans\\Queue\\InMemoryQueueDriver(\$options, \$clock);
\$queue = new \\Renesans\\Queue\\Queue(\$driver, \$registry, \$options, null, \$clock);
\$queue->push('fallback.job');
\$worker = new \\Renesans\\Queue\\Worker(\$driver, \$registry, \$options, \$logger, \$clock);
\$handled = (int) \\Renesans\\Database\\CoroutineRunner::run(static fn (): int => \$worker->run('default', 1));
echo json_encode([
    'pcntl' => false,
    'handled' => \$handled,
    'count' => \$count,
    'warnings' => \$logger->warnings,
    'size' => \$driver->size('default'),
    'stop' => \$worker->getStopReason(),
]);
PHP;

        $process = proc_open([PHP_BINARY, '-n', '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (!is_resource($process)) {
            self::fail('Unable to start PHP subprocess');
        }

        if (!isset($pipes[1], $pipes[2]) || !is_resource($pipes[1]) || !is_resource($pipes[2])) {
            proc_close($process);
            self::fail('Unable to open subprocess pipes');
        }

        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(0, $exitCode, is_string($stderr) ? $stderr : '');

        try {
            $decoded = json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            self::fail('Invalid fallback script output: ' . $error->getMessage());
        }

        if (!is_array($decoded) || !isset($decoded['pcntl']) || !is_bool($decoded['pcntl'])) {
            self::fail('Fallback script returned an unexpected payload');
        }

        if ($decoded['pcntl']) {
            self::markTestSkipped('pcntl is compiled statically and cannot be disabled with -n');
        }

        self::assertFalse($decoded['pcntl']);
        self::assertSame(1, $decoded['handled'] ?? null);
        self::assertSame(1, $decoded['count'] ?? null);
        self::assertSame(0, $decoded['size'] ?? null);
        self::assertSame('max_jobs', $decoded['stop'] ?? null);
        $warnings = $decoded['warnings'] ?? null;
        self::assertIsArray($warnings);
        self::assertCount(1, $warnings);
        self::assertIsString($warnings[0] ?? null);
        self::assertStringContainsString('pcntl', $warnings[0]);
    }
}
