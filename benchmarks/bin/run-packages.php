<?php

declare(strict_types=1);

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

$options = Result::parseOptions($argv);

if (isset($options['help'])) {
    echo <<<'TXT'
    Usage: php bin/run-packages.php [options]

      --quick              smaller iteration counts
      --only=a,b           run only selected groups (saves packages-<only>-latest.json)
      --timeout=300        per-script timeout in seconds
      --help               show help

    Partial run (--only=...) never overwrites the full packages-latest.json report.
    Exit codes: 0 = measured, 1 = nothing measured or failures without fallback, 2 = bad options.

    TXT;
    exit(0);
}

$quick = isset($options['quick']);
$baseDir = dirname(__DIR__);
$timeout = (float) Result::stringOption($options, 'timeout', $quick ? '120' : '300');
$onlyOption = Result::stringOption($options, 'only', '');

if ($timeout <= 0.0) {
    fwrite(STDERR, "Timeout must be positive\n");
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
    $command = [PHP_BINARY, $script];

    if ($quick) {
        $command[] = '--quick';
    }

    $result = runProcess($command, $baseDir, $timeout);
    $parsed = parseJsonLines($result['stdout']);

    foreach ($parsed as $record) {
        $record['group'] = $record['group'] ?? $group;
        $record['package'] = $record['package'] ?? $group;
        $records[] = $record;

        if (($record['skipped'] ?? false) === true) {
            printf("  %-36s SKIPPED: %s\n", (string) $record['benchmark'], (string) ($record['reason'] ?? 'skipped'));
            continue;
        }

        $line = sprintf('  %-36s %12.1f ops/s', (string) $record['benchmark'], (float) ($record['ops_per_sec'] ?? 0.0));

        if (isset($record['rtt_avg_ms'])) {
            $line .= sprintf('  avg=%.4f ms', (float) $record['rtt_avg_ms']);
        }

        if (isset($record['memory_peak_bytes'])) {
            $line .= sprintf('  mem=%.1f MB', (float) $record['memory_peak_bytes'] / 1_048_576);
        }

        echo $line . "\n";
    }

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
        'quick' => $quick,
        'only' => $only,
        'partial' => $partial,
        'timeout' => $timeout,
    ],
    'environment' => [
        'php' => PHP_VERSION,
        'openswoole' => phpversion('openswoole') ?: null,
        'opcache_jit' => ini_get('opcache.jit'),
        'opcache_jit_buffer_size' => ini_get('opcache.jit_buffer_size'),
    ],
    'records' => $records,
    'failures' => $failures,
];

$resultsDir = $baseDir . '/results';

if (!is_dir($resultsDir)) {
    @mkdir($resultsDir, 0777, true);
}

$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
file_put_contents($resultsDir . '/' . $latestFile, $json);
file_put_contents($resultsDir . '/packages-run-' . date('Ymd-His') . '.json', $json);

echo "\nReport saved to benchmarks/results/{$latestFile}\n";

if ($records === [] || $failures !== []) {
    exit(1);
}

exit(0);
