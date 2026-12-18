<?php

declare(strict_types=1);

use Renesans\DevServer\ChangeCollector;
use Renesans\DevServer\ChildProcess;
use Renesans\DevServer\DevServer;
use Renesans\DevServer\DevServerOptions;
use Renesans\DevServer\FileChange;
use Renesans\DevServer\FileChangeBatch;
use Renesans\DevServer\FileChangeType;
use Renesans\DevServer\FileWatcherInterface;
use Renesans\DevServer\InotifyWatcher;
use Renesans\DevServer\PathFilter;
use Renesans\DevServer\ProcessInterface;
use Renesans\Runtime\Runtime;
use Renesans\Runtime\RuntimeOptions;
use Renesans\Runtime\WorkerInterface;
use Renesans\Runtime\WorkerProcess;
use Renesans\Runtime\WorkerStatus;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$skipBench = static function (string $name, string $package, string $reason, string $notes) use ($emit): void {
    $emit([
        'benchmark' => $name,
        'package' => $package,
        'skipped' => true,
        'reason' => $reason,
        'notes' => $notes,
    ]);
};

$runBench = static function (string $name, string $package, string $notes, callable $operation) use ($budget, $warmup, $emit): void {
    try {
        for ($i = 0; $i < $warmup; $i++) {
            $operation();
        }

        $ops = 0;
        $elapsedNs = 0;
        $chunk = 32;

        while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $ops += $chunk;
            $chunk = min($chunk * 2, 8192);
        }

        $seconds = $elapsedNs / 1_000_000_000;
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
            'rtt_avg_ms' => null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ]);
    } catch (Throwable $error) {
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => $notes,
        ]);
    }
};

$runBench('runtime_options_create', 'runtime', 'RuntimeOptions construction with custom values and validation', static function (): void {
    new RuntimeOptions(
        workers: 4,
        gracefulTimeout: 5.0,
        maxRestarts: 10,
        restartBackoff: 0.2,
        maxRestartBackoff: 4.0,
        restartResetSeconds: 30.0,
        memoryLimitMb: 256,
        memoryCheckInterval: 0.25,
        startupTimeout: 5.0,
    );
});

$runBench('runtime_options_validate_reject', 'runtime', 'RuntimeOptions validation failure path via InvalidArgumentException', static function (): void {
    try {
        new RuntimeOptions(workers: 0);
    } catch (InvalidArgumentException) {
    }

    try {
        new RuntimeOptions(gracefulTimeout: 0.0);
    } catch (InvalidArgumentException) {
    }

    try {
        new RuntimeOptions(memoryLimitMb: 0);
    } catch (InvalidArgumentException) {
    }
});

$runBench('runtime_construct_command_runtime', 'runtime', 'Runtime construction with string command, options and logger without forking', static function (): void {
    $runtime = new Runtime(
        'php worker.php',
        new RuntimeOptions(workers: 2),
        static function (string $level, string $message, array $context): void {
        },
    );
    $runtime->getOptions();
    $runtime->getGeneration();
    $runtime->getWorkers();
});

$runBench('runtime_construct_validations', 'runtime', 'Runtime construction validation of list commands including rejection path', static function (): void {
    try {
        new Runtime(['/usr/bin/php', '']);
    } catch (InvalidArgumentException) {
    }

    new Runtime(['/usr/bin/php', 'worker.php']);
    new Runtime(static fn (int $slot): WorkerInterface => new class implements WorkerInterface {
        public function start(): void
        {
        }

        public function run(): void
        {
        }

        public function stop(?float $timeout = null): void
        {
        }

        public function reload(): void
        {
        }
    });
});

$runBench('runtime_worker_process_state', 'runtime', 'WorkerProcess state transitions and accessor methods', static function (): void {
    $worker = new WorkerProcess(0, 12345, 1, 1000.0);
    $worker->setStatus(WorkerStatus::Ready);
    $worker->isReady();
    $worker->setStatus(WorkerStatus::Stopping);
    $worker->isStopping();
    $worker->setStopDeadline(1005.0);
    $worker->getStopDeadline();
    $worker->setMemoryMb(42.5);
    $worker->getMemoryMb();
    $worker->markKillSent();
    $worker->isKillSent();
    $worker->markMemoryRestart();
    $worker->isMemoryRestart();
    $worker->getId();
    $worker->getPid();
    $worker->getGeneration();
    $worker->getStartedAt();
});

$runBench('dev_server_options_create', 'dev-server', 'DevServerOptions construction and validation with custom paths/patterns/extensions/env', static function (): void {
    new DevServerOptions(
        watchPaths: ['/app/src', '/app/config', '/app/public', '/app/bootstrap.php'],
        ignorePatterns: ['vendor', 'node_modules', '.git', '.phpunit.cache', '*.log', 'tmp*', '/^cache\//', '/\.tmp$/'],
        extensions: ['php', 'json', 'env', 'yaml'],
        debounceMs: 150,
        restartDelayMs: 25,
        workingDirectory: '/app',
        env: ['APP_ENV' => 'dev', 'DEBUG' => '1'],
    );
});

$runBench('dev_server_options_validate_reject', 'dev-server', 'DevServerOptions validation failure paths via InvalidArgumentException', static function (): void {
    try {
        new DevServerOptions(debounceMs: -1);
    } catch (InvalidArgumentException) {
    }

    try {
        new DevServerOptions(ignorePatterns: ['/[/']);
    } catch (InvalidArgumentException) {
    }

    try {
        new DevServerOptions(env: ['' => 'value']);
    } catch (InvalidArgumentException) {
    }
});

$filterPatterns = ['vendor', 'node_modules', '.git', '.phpunit.cache', '*.log', 'tmp*', 'src/generated', '/^cache\//', '/\.tmp$/'];
$filterExtensions = ['php', 'json', 'env'];
$filterRoot = '/app/project';
$filterPaths = [];

for ($i = 0; $i < 16; $i++) {
    $filterPaths[] = $filterRoot . '/src/Module' . $i . '/Controller' . $i . '.php';
    $filterPaths[] = $filterRoot . '/vendor/pkg' . $i . '/File' . $i . '.php';
    $filterPaths[] = $filterRoot . '/cache/item' . $i . '.php';
    $filterPaths[] = $filterRoot . '/logs/worker' . $i . '.log';
    $filterPaths[] = $filterRoot . '/src/tmpbuild/file' . $i . '.json';
}

$pathFilter = new PathFilter([$filterRoot], $filterPatterns, $filterExtensions);

$runBench('dev_server_path_filter_match_cached', 'dev-server', 'PathFilter isIgnored + extensionAllowed over 80 cached absolute paths with segment/glob/regex patterns', static function () use ($pathFilter, $filterPaths): void {
    foreach ($filterPaths as $path) {
        if (!$pathFilter->isIgnored($path)) {
            $pathFilter->extensionAllowed($path);
        }
    }
});

$runBench('dev_server_path_filter_match_cold', 'dev-server', 'PathFilter isIgnored cold cache over 80 absolute paths with segment/glob/regex patterns', static function () use ($filterPatterns, $filterExtensions, $filterRoot, $filterPaths): void {
    $filter = new PathFilter([$filterRoot], $filterPatterns, $filterExtensions);

    foreach ($filterPaths as $path) {
        if (!$filter->isIgnored($path)) {
            $filter->extensionAllowed($path);
        }
    }
});

$runBench('dev_server_path_filter_construct', 'dev-server', 'PathFilter construction with deduplicated roots, segment/glob/regex patterns and extensions', static function () use ($filterPatterns, $filterExtensions, $filterRoot): void {
    new PathFilter(
        [$filterRoot, $filterRoot . '/packages', $filterRoot . '/src', $filterRoot],
        $filterPatterns,
        $filterExtensions,
    );
});

$uniquePathCounter = 0;

$runBench('dev_server_path_filter_uncached', 'dev-server', 'PathFilter isIgnored + extensionAllowed cache miss on unique paths', static function () use ($pathFilter, $filterRoot, &$uniquePathCounter): void {
    $path = $filterRoot . '/src/Generated' . ($uniquePathCounter++) . '/File.php';

    if (!$pathFilter->isIgnored($path)) {
        $pathFilter->extensionAllowed($path);
    }
});

$types = [FileChangeType::Modified, FileChangeType::Added, FileChangeType::Modified, FileChangeType::Deleted];
$events = [];

for ($i = 0; $i < 64; $i++) {
    $index = $i % 8;
    $events[] = new FileChange($filterRoot . '/src/Module' . $index . '/File' . $index . '.php', $types[$i % 4]);
}

$runBench('dev_server_batch_merge', 'dev-server', 'ChangeCollector merge deduplication of 64 events across 8 paths into FileChangeBatch', static function () use ($events): void {
    $collector = new ChangeCollector();

    foreach ($events as $event) {
        $collector->merge($event);
    }

    $batch = $collector->toBatch();
    $batch->paths();
    $batch->count();
});

$singleBatch = new FileChangeBatch($events);

$runBench('dev_server_batch_paths', 'dev-server', 'FileChangeBatch paths/count/isEmpty over 64 changes', static function () use ($singleBatch): void {
    $singleBatch->paths();
    $singleBatch->count();
    $singleBatch->isEmpty();
});

$runBench('dev_server_fake_cycle', 'dev-server', 'DevServer run cycle with fake watcher batch and fake process (stop on second poll, no sleep)', static function (): void {
    $state = new stdClass();
    $state->server = null;
    $state->watcherCalls = 0;
    $state->processStarts = 0;
    $state->messages = 0;
    $state->process = new class implements ProcessInterface {
        public function isRunning(): bool
        {
            return true;
        }

        public function getPid(): ?int
        {
            return 4242;
        }

        public function sendSignal(int $signal): bool
        {
            return true;
        }

        public function stop(float $timeoutSeconds, ?int $signal = null): int
        {
            return 0;
        }

        public function wait(): int
        {
            return 0;
        }

        public function getExitCode(): ?int
        {
            return 0;
        }

        public function close(): void
        {
        }
    };
    $watcher = new class ($state) implements FileWatcherInterface {
        public function __construct(private readonly stdClass $state)
        {
        }

        public function nextBatch(float $timeoutSeconds): ?FileChangeBatch
        {
            $this->state->watcherCalls++;

            if ($this->state->watcherCalls === 1) {
                return new FileChangeBatch([
                    new FileChange('/app/src/a.php', FileChangeType::Modified),
                    new FileChange('/app/src/b.php', FileChangeType::Added),
                ]);
            }

            $server = $this->state->server;

            if ($server instanceof DevServer) {
                $server->stop();
            }

            return null;
        }

        public function close(): void
        {
        }
    };
    $options = new DevServerOptions(
        watchPaths: ['/app'],
        debounceMs: 0,
        restartDelayMs: 0,
        stopTimeoutSeconds: 0.5,
    );
    $server = new DevServer(
        [PHP_BINARY, '-r', 'echo 1;'],
        $options,
        static function (string $message) use ($state): void {
            $state->messages++;
        },
        $watcher,
        static function (string|array $command, DevServerOptions $opts) use ($state): ProcessInterface {
            $state->processStarts++;

            return $state->process;
        },
    );
    $state->server = $server;
    $server->run();
    $server->getRestartCount();
    $server->getPid();
});

$runBench('dev_server_child_process_reject', 'dev-server', 'ChildProcess command validation rejection paths without spawning', static function (): void {
    try {
        new ChildProcess('');
    } catch (InvalidArgumentException) {
    }

    try {
        new ChildProcess(['php', '']);
    } catch (InvalidArgumentException) {
    }

    try {
        new ChildProcess('php', '/nonexistent-dir-renesans');
    } catch (InvalidArgumentException) {
    }
});

$runBench('dev_server_child_process_wait_short', 'dev-server', 'ChildProcess spawn php -r exit(3) + wait + close and verify exit code', static function (): void {
    $process = new ChildProcess([PHP_BINARY, '-r', 'exit(3);']);

    try {
        if ($process->wait() !== 3) {
            throw new RuntimeException('Unexpected exit code');
        }
    } finally {
        $process->close();
    }
});

$finishedProcess = new ChildProcess([PHP_BINARY, '-r', 'exit(0);']);
$finishedProcess->wait();

$runBench('dev_server_child_process_poll_finished', 'dev-server', 'ChildProcess isRunning/getExitCode/getPid polling on finished process', static function () use ($finishedProcess): void {
    $finishedProcess->isRunning();
    $finishedProcess->getExitCode();
    $finishedProcess->getPid();
});

$finishedProcess->close();

if (extension_loaded('inotify')) {
    $tempRoot = sys_get_temp_dir() . '/renesans-bench-runtime-dev-server-' . bin2hex(random_bytes(6));
    mkdir($tempRoot, 0777, true);
    file_put_contents($tempRoot . '/root.php', '<?php');

    $runBench('dev_server_watcher_create_close', 'dev-server', 'InotifyWatcher construction on temporary directory + close', static function () use ($tempRoot): void {
        $watcher = new InotifyWatcher([$tempRoot], ['vendor', '*.log', '/^cache\//'], ['php'], 20);
        $watcher->close();
    });

    $emptyWatcher = new InotifyWatcher([$tempRoot], [], ['php'], 10);

    $runBench('dev_server_watcher_next_batch_empty', 'dev-server', 'InotifyWatcher::nextBatch(0.0) with no pending events', static function () use ($emptyWatcher): void {
        $emptyWatcher->nextBatch(0.0);
    });

    $emptyWatcher->close();

    $batchWatcher = new InotifyWatcher([$tempRoot], [], ['php'], 0);
    $batchFile = $tempRoot . '/batch.php';
    file_put_contents($batchFile, '<?php');
    $batchWatcher->nextBatch(0.2);

    $runBench('dev_server_watcher_next_batch_fast', 'dev-server', 'InotifyWatcher nextBatch over a quick single-file modification batch (debounce 0)', static function () use ($batchWatcher, $batchFile): void {
        file_put_contents($batchFile, "<?php\n");
        $batch = $batchWatcher->nextBatch(0.5);

        if ($batch === null) {
            throw new RuntimeException('Expected watcher batch');
        }
    });

    $batchWatcher->close();
    @unlink($batchFile);
    @unlink($tempRoot . '/root.php');
    @rmdir($tempRoot);
} else {
    $skipBench('dev_server_watcher_create_close', 'dev-server', 'ext-inotify is not loaded', 'InotifyWatcher construction on temporary directory + close');
    $skipBench('dev_server_watcher_next_batch_empty', 'dev-server', 'ext-inotify is not loaded', 'InotifyWatcher::nextBatch(0.0) with no pending events');
    $skipBench('dev_server_watcher_next_batch_fast', 'dev-server', 'ext-inotify is not loaded', 'InotifyWatcher nextBatch over a quick single-file modification batch');
}
