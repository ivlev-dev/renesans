<?php

declare(strict_types=1);

use Renesans\Benchmarks\Environment;
use Renesans\Benchmarks\PhpCommand;
use Renesans\Benchmarks\Report;
use Renesans\Benchmarks\Result;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * @param list<string> $command
 * @return array{exit:int,stdout:string,stderr:string,timed_out:bool}
 */
function runProcess(array $command, string $cwd, float $timeout): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes, $cwd);

    if (!is_resource($process)) {
        return ['exit' => 1, 'stdout' => '', 'stderr' => 'failed to start process', 'timed_out' => false];
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $timedOut = false;
    $deadline = microtime(true) + $timeout;

    while (true) {
        $read = [$pipes[1], $pipes[2]];
        $write = null;
        $except = null;
        $ready = @stream_select($read, $write, $except, 0, 100_000);

        if ($ready !== false && $ready > 0) {
            foreach ($read as $pipe) {
                $chunk = (string) stream_get_contents($pipe);

                if ($pipe === $pipes[1]) {
                    $stdout .= $chunk;
                } else {
                    $stderr .= $chunk;
                }
            }
        }

        $status = proc_get_status($process);

        if (!$status['running']) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            break;
        }

        if (microtime(true) >= $deadline) {
            $timedOut = true;
            proc_terminate($process, SIGTERM);
            usleep(200_000);
            $status = proc_get_status($process);
            if ($status['running']) {
                proc_terminate($process, SIGKILL);
                usleep(200_000);
            }
            $stderr .= "\n[runner] timeout after {$timeout}s";
            break;
        }
    }

    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_get_status($process)['exitcode'];
    proc_close($process);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'timed_out' => $timedOut];
}

/**
 * @return list<array<string, mixed>>
 */
function parseJsonLines(string $stdout): array
{
    $records = [];

    foreach (explode("\n", $stdout) as $line) {
        $line = trim($line);

        if ($line === '' || $line[0] !== '{') {
            continue;
        }

        $decoded = json_decode($line, true);

        if (is_array($decoded) && isset($decoded['benchmark'])) {
            $records[] = $decoded;
        }
    }

    return $records;
}

/**
 * @param list<array<string, mixed>> $records
 * @return list<array<string, mixed>>
 */
function normalizeGroupRecords(array $records, string $group): array
{
    foreach ($records as $index => $record) {
        $record['group'] = $record['group'] ?? $group;
        $record['package'] = $record['package'] ?? $group;
        $records[$index] = $record;
    }

    return $records;
}

/**
 * @param list<array<string, mixed>> $records
 */
function recordsNeedExternalRepeats(array $records): bool
{
    foreach ($records as $record) {
        if (($record['skipped'] ?? false) === true) {
            continue;
        }

        if (($record['repeatable'] ?? null) === false || ($record['single_run'] ?? false) === true || ($record['synthetic_rounds'] ?? false) === true) {
            return true;
        }
    }

    return false;
}

/**
 * @param list<list<array<string, mixed>>> $runs
 * @return list<array<string, mixed>>
 */
function aggregatePackageRuns(array $runs, string $mode): array
{
    $buckets = [];

    foreach ($runs as $run) {
        foreach ($run as $record) {
            $benchmark = (string) ($record['benchmark'] ?? '');
            $key = ($record['group'] ?? '') . '|' . ($record['package'] ?? '') . '|' . ($record['runtime'] ?? '') . '|' . $benchmark;

            if (!isset($buckets[$key])) {
                $buckets[$key] = ['records' => [], 'skipped' => null];
            }

            if (($record['skipped'] ?? false) === true) {
                if ($buckets[$key]['skipped'] === null) {
                    $buckets[$key]['skipped'] = $record;
                }
                continue;
            }

            $buckets[$key]['records'][] = $record;
        }
    }

    $aggregated = [];

    foreach ($buckets as $bucket) {
        if ($bucket['records'] === []) {
            if ($bucket['skipped'] !== null) {
                $aggregated[] = $bucket['skipped'];
            }
            continue;
        }

        $first = $bucket['records'][0];
        $benchmark = (string) ($first['benchmark'] ?? '');
        $merged = \Renesans\Benchmarks\BenchmarkRunner::aggregate($bucket['records'], $benchmark, '', $mode);
        unset($merged['runtime']);
        $merged['benchmark'] = $benchmark;
        if (isset($first['group'])) {
            $merged['group'] = $first['group'];
        }
        if (isset($first['package'])) {
            $merged['package'] = $first['package'];
        }
        if (isset($first['notes'])) {
            $merged['notes'] = $first['notes'];
        }
        $count = count($bucket['records']);
        $merged['repeatable'] = $count >= 2;
        $merged['single_run'] = $count < 2;
        $merged['synthetic_rounds'] = false;
        $aggregated[] = $merged;
    }

    return $aggregated;
}

$options = Result::parseOptions($argv);

if (isset($options['help'])) {
    echo <<<'TXT'
    Usage: php bin/run-packages.php [options]

      --quick              quick mode: smaller total budget, 3 rounds per benchmark
      --mode=quick|full    explicit mode (quick/full); --quick is legacy alias
      --only=a,b           run only selected groups (saves packages-<only>-latest.json)
      --timeout=420        per-script timeout in seconds (quick default 240)
      --require-quiet      fail if load_average/cpu_count is above threshold
      --help               show help

    Partial run (--only=...) never overwrites the full packages-latest.json report.
    Exit codes: 0 = measured, 1 = nothing measured or failures without fallback, 2 = bad options.

    TXT;
    exit(0);
}

$startTime = microtime(true);
$loadStart = Environment::loadAverages()[0];
$modeOption = Result::stringOption($options, 'mode', '');
if ($modeOption !== '' && $modeOption !== 'quick' && $modeOption !== 'full') {
    fwrite(STDERR, "Option --mode must be quick or full\n");
    exit(2);
}
$quick = isset($options['quick']) || $modeOption === 'quick';
if ($modeOption === 'full') {
    $quick = false;
}
if (isset($options['quick']) && $modeOption === 'full') {
    fwrite(STDERR, "--quick and --mode=full conflict\n");
    exit(2);
}
$mode = $quick ? 'quick' : 'full';
$baseDir = dirname(__DIR__);
$timeout = (float) Result::stringOption($options, 'timeout', $quick ? '240' : '420');
$onlyOption = Result::stringOption($options, 'only', '');

if ($timeout <= 0.0) {
    fwrite(STDERR, "Timeout must be positive\n");
    exit(2);
}

if (Environment::requireQuiet(isset($options['require-quiet']), 'run-packages.php')) {
    exit(2);
}

$only = $onlyOption === ''
    ? null
    : array_values(array_filter(array_map('trim', explode(',', $onlyOption)), static fn (string $item): bool => $item !== ''));

$scripts = glob($baseDir . '/bin/packages/*.php') ?: [];
sort($scripts, SORT_STRING);
$records = [];
$failures = [];
$startedAt = date(DATE_ATOM);

foreach ($scripts as $script) {
    $group = basename($script, '.php');

    if ($only !== null && !in_array($group, $only, true)) {
        continue;
    }

    echo "== {$group} ==\n";
    $command = PhpCommand::script($script, $quick ? ['--quick'] : []);
    $targetRepeats = \Renesans\Benchmarks\BenchmarkRunner::roundsForMode($mode);

    $result = runProcess($command, $baseDir, $timeout);
    $parsed = normalizeGroupRecords(parseJsonLines($result['stdout']), $group);

    if ($parsed === [] || $result['exit'] !== 0) {
        $reason = trim($result['stderr']);
        if ($reason === '') {
            $reason = "script exited with code {$result['exit']} without results";
        }
        $failures[] = [
            'group' => $group,
            'reason' => $reason,
            'exit' => $result['exit'],
            'timed_out' => $result['timed_out'],
        ];
        echo "  [failure] {$reason}\n";
    } elseif (recordsNeedExternalRepeats($parsed) && $targetRepeats > 1) {
        $runs = [$parsed];
        echo "  [repeats] {$targetRepeats} независимых запусков скрипта для adapter-записей\n";

        for ($repeat = 1; $repeat < $targetRepeats; $repeat++) {
            $repeatResult = runProcess($command, $baseDir, $timeout);

            if ($repeatResult['exit'] !== 0) {
                $reason = trim($repeatResult['stderr']);
                if ($reason === '') {
                    $reason = "repeat {$repeat} exited with code {$repeatResult['exit']} without results";
                }
                $failures[] = [
                    'group' => $group,
                    'reason' => $reason,
                    'exit' => $repeatResult['exit'],
                    'timed_out' => $repeatResult['timed_out'],
                ];
                echo "  [failure] {$reason}\n";
                break;
            }

            $repeatRecords = normalizeGroupRecords(parseJsonLines($repeatResult['stdout']), $group);

            if ($repeatRecords === []) {
                $failures[] = [
                    'group' => $group,
                    'reason' => "repeat {$repeat} produced no records",
                    'exit' => $repeatResult['exit'],
                    'timed_out' => $repeatResult['timed_out'],
                ];
                break;
            }

            $runs[] = $repeatRecords;
        }

        $parsed = aggregatePackageRuns($runs, $mode);
    }

    foreach ($parsed as $record) {
        $records[] = $record;

        if (($record['skipped'] ?? false) === true) {
            printf("  %-36s SKIPPED: %s\n", (string) $record['benchmark'], (string) ($record['reason'] ?? 'skipped'));
            continue;
        }

        $line = sprintf('  %-36s %12.1f ops/s (rounds=%d)', (string) $record['benchmark'], (float) ($record['ops_per_sec'] ?? 0.0), (int) ($record['rounds'] ?? 1));

        if (isset($record['rtt_avg_ms'])) {
            $line .= sprintf('  avg=%.4f ms', (float) $record['rtt_avg_ms']);
        }

        if (isset($record['stdev_percent']) && is_numeric($record['stdev_percent'])) {
            $line .= sprintf('  stdev=%.1f%%', (float) $record['stdev_percent']);
        }

        if (isset($record['memory_peak_bytes'])) {
            $line .= sprintf('  mem=%.1f MB', (float) $record['memory_peak_bytes'] / 1_048_576);
        }

        echo $line . "\n";
    }
}

$partial = $only !== null;
$latestFile = 'packages-latest.json';

if ($partial) {
    $slug = implode('-', array_map(
        static fn (string $group): string => preg_replace('/[^A-Za-z0-9_.-]+/', '_', $group) ?? 'group',
        $only,
    ));
    $slug = $slug === '' ? 'partial' : $slug;
    $latestFile = 'packages-' . $slug . '-latest.json';
}

$report = [
    'started_at' => $startedAt,
    'config' => [
        'only' => $only,
        'partial' => $partial,
        'timeout' => $timeout,
    ],
    'environment' => [
        'openswoole' => phpversion('openswoole') ?: null,
    ] + Environment::childProcessProfile(),
    'records' => $records,
    'failures' => $failures,
];

$report = Report::finalize($report, $startedAt, $startTime, $quick, $mode, $loadStart);
$resultsDir = $baseDir . '/results';
$runPrefix = $partial ? 'packages-' . $slug : 'packages';

try {
    $runFile = Report::save($resultsDir, $latestFile, $runPrefix, $report);
} catch (Throwable $e) {
    fwrite(STDERR, "cannot write report: {$e->getMessage()}\n");
    exit(1);
}

if (!empty($report['environment']['noisy'])) {
    echo 'WARN  noisy host: ' . ($report['environment']['noisy_reason'] ?? 'load_average/cpu_count above threshold') . "\n";
}

echo "\nReport saved to benchmarks/results/{$latestFile} ({$runFile})\n";

if ($records === [] || $failures !== []) {
    exit(1);
}

exit(0);
