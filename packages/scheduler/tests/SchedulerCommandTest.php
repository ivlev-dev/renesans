<?php

declare(strict_types=1);

namespace Renesans\Scheduler\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Bindings\Console\ConsoleKernel;
use Renesans\Console\Output;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Bindings\Scheduler\SchedulerServiceProvider;

final class SchedulerCommandTest extends TestCase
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

    /**
     * @param array<string, mixed> $schedulerConfig
     */
    private function makeApp(array $schedulerConfig): Application
    {
        $path = sys_get_temp_dir() . '/renesans-scheduler-command-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        $app = new Application($path, new Config([
            'scheduler' => $schedulerConfig,
        ]), new Env());
        $app->register(new SchedulerServiceProvider());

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
    public function scheduleRunExecutesDueTasksAndReportsResults(): void
    {
        $calls = 0;
        $app = $this->makeApp([
            'tasks' => [
                [
                    'name' => 'every-minute',
                    'expression' => '* * * * *',
                    'handler' => static function () use (&$calls): void {
                        $calls++;
                    },
                ],
            ],
        ]);

        $result = $this->runCommand($app, ['bin/console', 'schedule:run']);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertSame(1, $calls);
        self::assertStringContainsString('[success] every-minute', $result['stdout']);
    }

    #[Test]
    public function scheduleRunReturnsFailureWhenTaskFails(): void
    {
        $app = $this->makeApp([
            'tasks' => [
                [
                    'name' => 'broken',
                    'expression' => '* * * * *',
                    'handler' => static function (): void {
                        throw new \RuntimeException('boom');
                    },
                ],
            ],
        ]);

        $result = $this->runCommand($app, ['bin/console', 'schedule:run']);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('[failed] broken', $result['stderr']);
        self::assertStringContainsString('boom', $result['stderr']);
    }

    #[Test]
    public function scheduleListShowsRegisteredTasksAndNextRun(): void
    {
        $app = $this->makeApp([
            'timezone' => 'UTC',
            'tasks' => [
                [
                    'name' => 'list-task',
                    'expression' => '*/5 * * * *',
                    'handler' => static function (): void {
                    },
                    'without_overlapping' => true,
                    'lock_ttl_seconds' => 60,
                ],
            ],
        ]);

        $result = $this->runCommand($app, ['bin/console', 'schedule:list']);

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertStringContainsString('list-task', $result['stdout']);
        self::assertStringContainsString('*/5 * * * *', $result['stdout']);
        self::assertStringContainsString('UTC', $result['stdout']);
        self::assertStringContainsString('yes', $result['stdout']);
        self::assertStringContainsString('60', $result['stdout']);
    }

    #[Test]
    public function scheduleListReportsNoTasks(): void
    {
        $result = $this->runCommand($this->makeApp([]), ['bin/console', 'schedule:list']);

        self::assertSame(0, $result['code']);
        self::assertStringContainsString('No scheduled tasks.', $result['stdout']);
    }

    #[Test]
    public function scheduleWorkRunsImmediatelyAndStopsAfterMaxIterations(): void
    {
        $calls = 0;
        $app = $this->makeApp([
            'tasks' => [
                [
                    'name' => 'immediate',
                    'expression' => '* * * * *',
                    'handler' => static function () use (&$calls): void {
                        $calls++;
                    },
                ],
            ],
        ]);

        $startedAt = hrtime(true);
        $result = $this->runCommand($app, ['bin/console', 'schedule:work', '--max-iterations=1']);
        $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertSame(1, $calls);
        self::assertStringContainsString('Scheduler worker stopped.', $result['stdout']);
        self::assertLessThan(1.0, $elapsed);
    }

    #[Test]
    public function scheduleWorkSleepsUntilNextDueTaskInsteadOfBusyLooping(): void
    {
        $calls = 0;
        $app = $this->makeApp([
            'tasks' => [
                [
                    'name' => 'later',
                    'expression' => '* * * * *',
                    'handler' => static function () use (&$calls): void {
                        $calls++;
                    },
                ],
            ],
        ]);

        $startedAt = hrtime(true);
        $result = $this->runCommand($app, [
            'bin/console',
            'schedule:work',
            '--no-immediate',
            '--max-runtime=0.05',
        ]);
        $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertSame(0, $calls);
        self::assertGreaterThanOrEqual(0.03, $elapsed);
        self::assertLessThan(1.0, $elapsed);
    }

    #[Test]
    public function scheduleWorkStopsGracefullyOnSigterm(): void
    {
        if (
            !function_exists('posix_kill')
            || !function_exists('pcntl_signal')
            || !defined('SIGTERM')
        ) {
            self::markTestSkipped('pcntl/posix signals are not available');
        }

        $calls = 0;
        $app = $this->makeApp([
            'tasks' => [
                [
                    'name' => 'stop-signal',
                    'expression' => '* * * * *',
                    'handler' => static function () use (&$calls): void {
                        $calls++;
                        $pid = getmypid();
                        self::assertIsInt($pid);
                        posix_kill($pid, SIGTERM);
                    },
                ],
            ],
        ]);

        $startedAt = hrtime(true);
        $result = $this->runCommand($app, ['bin/console', 'schedule:work', '--max-runtime=1']);
        $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;

        self::assertSame(0, $result['code'], $result['stderr']);
        self::assertSame(1, $calls);
        self::assertStringContainsString('Scheduler worker stopped.', $result['stdout']);
        self::assertLessThan(0.5, $elapsed);
    }

    #[Test]
    public function scheduleWorkRejectsInvalidOptions(): void
    {
        $result = $this->runCommand($this->makeApp([]), [
            'bin/console',
            'schedule:work',
            '--max-iterations=0',
        ]);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('at least 1', $result['stderr']);
    }
}
