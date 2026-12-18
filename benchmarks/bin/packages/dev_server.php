<?php

declare(strict_types=1);

use Renesans\DevServer\ChangeCollector;
use Renesans\DevServer\DevServerOptions;
use Renesans\DevServer\FileChange;
use Renesans\DevServer\FileChangeBatch;
use Renesans\DevServer\FileChangeType;
use Renesans\DevServer\InotifyWatcher;
use Renesans\DevServer\PathFilter;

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

$runBench('dev_server_path_filter_match', 'dev-server', 'PathFilter isIgnored + extensionAllowed over 80 absolute paths with segment/glob/regex patterns', static function () use ($pathFilter, $filterPaths): void {
    foreach ($filterPaths as $path) {
        if (!$pathFilter->isIgnored($path)) {
            $pathFilter->extensionAllowed($path);
        }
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

    new FileChangeBatch($collector->toList());
});

$tempRoot = sys_get_temp_dir() . '/renesans-bench-dev-server-' . bin2hex(random_bytes(6));
mkdir($tempRoot, 0777, true);
file_put_contents($tempRoot . '/root.php', '<?php');

$runBench('dev_server_watcher_create_close', 'dev-server', 'InotifyWatcher construction on temporary directory + close', static function () use ($tempRoot): void {
    $watcher = new InotifyWatcher([$tempRoot], ['vendor', '*.log', '/^cache\//'], ['php'], 20);
    $watcher->close();
});

$emptyWatcher = null;
$runBench('dev_server_watcher_next_batch_empty', 'dev-server', 'InotifyWatcher::nextBatch(0.0) with no pending events', static function () use ($tempRoot, &$emptyWatcher): void {
    if ($emptyWatcher === null) {
        $emptyWatcher = new InotifyWatcher([$tempRoot], [], ['php'], 10);
    }

    $emptyWatcher->nextBatch(0.0);
});

if ($emptyWatcher instanceof InotifyWatcher) {
    $emptyWatcher->close();
}

@unlink($tempRoot . '/root.php');
@rmdir($tempRoot);
