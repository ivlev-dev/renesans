<?php

declare(strict_types=1);

use Renesans\Benchmarks\Result;
use Renesans\Benchmarks\Runtime;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Runs a child process with a wall-clock deadline and captures both streams.
 *
 * @param list<string> $command
 * @return array{exit:int,stdout:string,stderr:string,timed_out:bool}
 */
function runProcess(array $command, string $cwd, ?float $timeout = null): array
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
    $deadline = $timeout !== null ? microtime(true) + $timeout : null;
    while (true) {
        $read = [$pipes[1], $pipes[2]];
        $write = null;
        $except = null;
        $ready = @stream_select($read, $write, $except, 0, 200_000);
        if ($ready !== false) {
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
        if ($deadline !== null && microtime(true) >= $deadline) {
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
    $stdout .= (string) @stream_get_contents($pipes[1]);
    $stderr .= (string) @stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_get_status($process);
    $exit = $status['running'] ? 124 : $status['exitcode'];
    proc_close($process);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'timed_out' => $timedOut];
}

/**
 * @param array<string, mixed> $record
 */
function addRecord(array &$records, array &$skipped, array $record): void
{
    if (($record['skipped'] ?? false) === true) {
        $skipped[] = $record;
        return;
    }
    $records[] = $record;
}

/**
 * @param list<string> $command
 * @return array<string, mixed>
 */
function runMicro(string $benchmark, string $runtime, array $command, string $baseDir, float $timeout): array
{
    $result = runProcess($command, $baseDir, $timeout);
    $lines = array_values(array_filter(array_map('trim', explode("\n", $result['stdout'])), static fn (string $l): bool => $l !== ''));
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $decoded = json_decode($lines[$i], true);
        if (is_array($decoded)) {
            if (($decoded['skipped'] ?? false) === true && $result['timed_out']) {
                $decoded['reason'] = trim(($decoded['reason'] ?? '') . ' | ' . $result['stderr']);
            }
            return $decoded;
        }
    }
    $reason = trim($result['stderr']);
    if ($reason === '') {
        $reason = "process exited with code {$result['exit']} without JSON output";
    }

    return ['benchmark' => $benchmark, 'runtime' => $runtime, 'skipped' => true, 'reason' => $reason];
}

/**
 * @return array{process: resource, stdout: resource, stderr: resource, runtime: string}
 */
function startServer(string $runtime, int $port, string $baseDir): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $command = [PHP_BINARY, $baseDir . '/bin/servers/' . $runtime . '.php', '--port=' . $port];
    $process = proc_open($command, $descriptors, $pipes, $baseDir);
    if (!is_resource($process)) {
        throw new RuntimeException('failed to start server process');
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    return ['process' => $process, 'stdout' => $pipes[1], 'stderr' => $pipes[2], 'runtime' => $runtime];
}

/**
 * @param array{process: resource, stdout: resource, stderr: resource, runtime: string} $server
 */
function waitForReady(array $server, float $timeout = 20.0): string
{
    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        $read = [$server['stdout'], $server['stderr']];
        $write = null;
        $except = null;
        $ready = @stream_select($read, $write, $except, 0, 100_000);
        if ($ready !== false) {
            foreach ($read as $pipe) {
                $chunk = (string) stream_get_contents($pipe);
                if ($pipe === $server['stdout']) {
                    $stdout .= $chunk;
                    if (str_contains($stdout, "READY\n")) {
                        return '';
                    }
                } else {
                    $stderr .= $chunk;
                }
            }
        }
        $status = proc_get_status($server['process']);
        if (!$status['running']) {
            $stdout .= (string) stream_get_contents($server['stdout']);
            $stderr .= (string) stream_get_contents($server['stderr']);
            break;
        }
    }
    $tail = trim($stderr . "\n" . $stdout);

    return $tail !== '' ? $tail : 'server did not print READY';
}

/**
 * @param array{process: resource, stdout: resource, stderr: resource, runtime: string} $server
 */
function stopServer(array $server): bool
{
    $status = proc_get_status($server['process']);
    $clean = !$status['running'];
    if ($status['running']) {
        proc_terminate($server['process'], SIGTERM);
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($server['process']);
            if (!$status['running']) {
                $clean = true;
                break;
            }
            usleep(50_000);
        }
        if ($status['running']) {
            proc_terminate($server['process'], SIGKILL);
            usleep(300_000);
            $clean = !proc_get_status($server['process'])['running'];
        }
    }
    @fclose($server['stdout']);
    @fclose($server['stderr']);
    proc_close($server['process']);

    return $clean;
}

function parseLatencyToMs(string $value): ?float
{
    if (!preg_match('/^([\d.]+)(us|ms|s)$/', $value, $m)) {
        return null;
    }
    $number = (float) $m[1];

    return match ($m[2]) {
        'us' => $number / 1000,
        'ms' => $number,
        's' => $number * 1000,
        default => null,
    };
}

function durationSeconds(string $duration): float
{
    if (!preg_match('/^(\d+(?:\.\d+)?)(ms|s|m|h)?$/', trim($duration), $m)) {
        throw new InvalidArgumentException("Option --duration must look like 1500ms, 10s, 2m or 1h, got: {$duration}");
    }
    $value = (float) $m[1];

    return $value * match ($m[2] ?? 's') {
        'ms' => 0.001,
        'h' => 3600.0,
        'm' => 60.0,
        default => 1.0,
    };
}

/**
 * @return array{fields: array<string, mixed>, warnings: list<string>}
 */
function parseWrkReport(string $output): array
{
    $fields = [];
    $warnings = [];

    if (preg_match('/Requests\/sec:\s+([\d.]+)/', $output, $m)) {
        $fields['requests_per_sec'] = (float) $m[1];
    }
    if (preg_match('/^\s*(\d+) requests in\s+[\d.]+s/ms', $output, $m) || preg_match('/(\d+) requests in/', $output, $m)) {
        $fields['requests_completed'] = (int) $m[1];
    }
    if (preg_match('/^\s*Latency\s+([\d.]+\w+)/m', $output, $m)) {
        $fields['latency_avg_ms'] = parseLatencyToMs($m[1]);
    }
    if (preg_match('/^\s*Latency\s+[\d.]+\w+\s+[\d.]+\w+\s+([\d.]+\w+)/m', $output, $m)) {
        $fields['latency_max_ms'] = parseLatencyToMs($m[1]);
    }
    if (preg_match_all('/^\s+([\d.]+)%\s+([\d.]+\w+)$/m', $output, $pm, PREG_SET_ORDER)) {
        foreach ($pm as $match) {
            $fields['latency_p' . $match[1] . '_ms'] = parseLatencyToMs($match[2]);
        }
    }
    if (preg_match('/Non-2xx or 3xx responses:\s+(\d+)/', $output, $m) && (int) $m[1] > 0) {
        $warnings[] = "non-2xx responses: {$m[1]}";
        $fields['non_2xx'] = (int) $m[1];
    }
    if (preg_match('/Socket errors:([^\n]+)/', $output, $m)) {
        $errors = trim($m[1]);
        preg_match_all('/(\w+)\s+(\d+)/', $errors, $se, PREG_SET_ORDER);
        $failed = 0;
        foreach ($se as $match) {
            $failed += (int) $match[2];
        }
        if ($failed > 0) {
            $warnings[] = "socket errors: {$errors}";
            $fields['socket_errors'] = $errors;
        }
    }

    return ['fields' => $fields, 'warnings' => $warnings];
}

/**
 * Detects benchmark servers that outlived their parent — a leftover process invalidates the
 * port allocation of the next run.
 *
 * @return list<string>
 */
function findLeftoverServers(): array
{
    $found = [];
    $selfPid = getmypid();
    foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') {
            continue;
        }
        $pid = (int) preg_replace('/\D+/', '', basename(dirname($file)));
        if ($pid === $selfPid) {
            continue;
        }
        foreach (explode("\0", rtrim($raw, "\0")) as $arg) {
            if (str_contains($arg, '/bin/servers/')) {
                $found[] = $pid . ':' . basename($arg);
                break;
            }
        }
    }

    return $found;
}

function printUsage(): void
{
    echo <<<TXT
    Usage: php bin/run-all.php [options]

      --runtimes=a,b        renesans,revolt,workerman,openswoole (default: all)
      --quick               small parameters, ~1 minute instead of several minutes
      --duration=10s        wrk duration per server
      --warmup=0            discarded wrk pass per server, e.g. 1s (off by default, see README)
      --threads=2           wrk threads
      --connections=100     wrk connections
      --timer-ops=100000    timers per timer/timer_cancel run
      --defer-ops=1000000   deferred callbacks per defer run
      --coroutines=1000     coroutines per coroutine run
      --rounds=100          yields per coroutine
      --pingpong-requests=10000
      --timeout=300         seconds before a micro benchmark child is killed
      --skip-wrk            skip tcp_echo
      --skip-pingpong       skip pingpong
      --help                this text

    Exit codes: 0 = measured something, 1 = nothing measured or leftover processes, 2 = bad options.

    TXT;
}

$startTime = microtime(true);
$startedAt = date(DATE_ATOM);

$options = Result::parseOptions($argv);

if (isset($options['help'])) {
    printUsage();
    exit(0);
}

$quick = isset($options['quick']);

try {
    $runtimes = Runtime::fromOption(isset($options['runtimes']) && $options['runtimes'] !== true ? (string) $options['runtimes'] : null);
    $duration = Result::stringOption($options, 'duration', $quick ? '2s' : '10s');
    $warmup = Result::stringOption($options, 'warmup', '0');
    $threads = Result::intOption($options, 'threads', 2);
    $connections = Result::intOption($options, 'connections', $quick ? 50 : 100);
    $timerOps = Result::intOption($options, 'timer-ops', $quick ? 20_000 : 100_000);
    $deferOps = Result::intOption($options, 'defer-ops', $quick ? 100_000 : 1_000_000);
    $coroutines = Result::intOption($options, 'coroutines', $quick ? 200 : 1_000);
    $rounds = Result::intOption($options, 'rounds', $quick ? 50 : 100);
    $pingpongRequests = Result::intOption($options, 'pingpong-requests', $quick ? 2_000 : 10_000);
    $microTimeout = (float) Result::intOption($options, 'timeout', $quick ? 60 : 300);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n\n");
    printUsage();
    exit(2);
}

$durationSeconds = durationSeconds($duration);
$warmupSeconds = $warmup === '0' ? 0.0 : durationSeconds($warmup);
$skipWrk = isset($options['skip-wrk']);
$skipPingpong = isset($options['skip-pingpong']);

$baseDir = dirname(__DIR__);
$records = [];
$skipped = [];
$warnings = [];
$warned = [];

foreach (['timer', 'timer_cancel', 'defer', 'coroutine'] as $benchmark) {
    foreach ($runtimes as $runtime) {
        if (!Runtime::isAvailable($runtime)) {
            addRecord($records, $skipped, ['benchmark' => $benchmark, 'runtime' => $runtime, 'skipped' => true, 'reason' => Runtime::unavailableReason($runtime)]);
            continue;
        }
        $command = [PHP_BINARY, $baseDir . '/bin/' . ($benchmark === 'timer_cancel' ? 'timer' : $benchmark) . '.php', '--runtime=' . $runtime];
        $command[] = $benchmark === 'coroutine' ? '--coroutines=' . $coroutines : ($benchmark === 'defer' ? '--ops=' . $deferOps : '--ops=' . $timerOps);
        if ($benchmark === 'coroutine') {
            $command[] = '--rounds=' . $rounds;
        }
        if ($benchmark === 'timer_cancel') {
            $command[] = '--mode=cancel';
        }
        $record = runMicro($benchmark, $runtime, $command, $baseDir, $microTimeout);
        addRecord($records, $skipped, $record);
        printf("  %-12s %-11s %s\n", $benchmark, $runtime, ($record['skipped'] ?? false) === true ? 'SKIPPED: ' . ($record['reason'] ?? 'no reason') : sprintf('%.0f ops/s', $record['ops_per_sec'] ?? 0));
    }
}

if (!$skipWrk) {
    $port = 9001;
    foreach ($runtimes as $runtime) {
        $benchmark = 'tcp_echo';
        if (!Runtime::isAvailable($runtime)) {
            addRecord($records, $skipped, ['benchmark' => $benchmark, 'runtime' => $runtime, 'skipped' => true, 'reason' => Runtime::unavailableReason($runtime)]);
            continue;
        }
        $server = null;
        try {
            $server = startServer($runtime, $port, $baseDir);
            $error = waitForReady($server);
            if ($error !== '') {
                throw new RuntimeException($error);
            }
            if ($warmupSeconds > 0.0) {
                $warm = runProcess([
                    'wrk',
                    '-t' . $threads,
                    '-c' . $connections,
                    '-d' . max(1, (int) round($warmupSeconds)) . 's',
                    'http://127.0.0.1:' . $port . '/',
                ], $baseDir, $warmupSeconds + 30.0);
                if (!proc_get_status($server['process'])['running']) {
                    throw new RuntimeException(
                        'server exited during warmup (' . trim((string) @stream_get_contents($server['stderr'])) . ')',
                    );
                }
                if (preg_match('/Socket errors:[^\n]*[1-9]/', $warm['stderr'] . $warm['stdout'])) {
                    $warnings[] = "tcp_echo/{$runtime}: warmup reported socket errors";
                }
            }
            $wrk = runProcess([
                'wrk',
                '-t' . $threads,
                '-c' . $connections,
                '-d' . $duration,
                '--latency',
                'http://127.0.0.1:' . $port . '/',
            ], $baseDir, $durationSeconds + 30.0);
            if ($wrk['exit'] !== 0) {
                throw new RuntimeException(trim($wrk['stderr']) ?: "wrk exited with code {$wrk['exit']}");
            }
            $parsed = parseWrkReport($wrk['stdout']);
            if (($parsed['fields']['requests_per_sec'] ?? null) === null) {
                throw new RuntimeException('failed to parse wrk output: ' . trim($wrk['stdout']));
            }
            if ($parsed['warnings'] !== []) {
                foreach ($parsed['warnings'] as $warning) {
                    $warnings[] = "tcp_echo/{$runtime}: {$warning}";
                }
                $warned['tcp_echo/' . $runtime] = true;
            }
            $clean = stopServer($server);
            $server = null;
            if (!$clean) {
                $warnings[] = "tcp_echo/{$runtime}: server process did not exit on SIGTERM";
                $warned['tcp_echo/' . $runtime] = true;
            }
            addRecord($records, $skipped, $parsed['fields'] + [
                'benchmark' => $benchmark,
                'runtime' => $runtime,
                'port' => $port,
                'threads' => $threads,
                'connections' => $connections,
                'duration' => $duration,
                'warmup' => $warmup,
                'tool' => 'wrk',
                'raw' => $wrk['stdout'],
            ]);
            printf("  %-12s %-11s %.0f req/s\n", $benchmark, $runtime, $parsed['fields']['requests_per_sec']);
        } catch (Throwable $e) {
            $serverOutput = '';
            if ($server !== null) {
                $serverOutput = trim((string) @stream_get_contents($server['stderr']));
                stopServer($server);
            }
            $reason = $serverOutput !== '' ? $e->getMessage() . ' | server: ' . $serverOutput : $e->getMessage();
            addRecord($records, $skipped, ['benchmark' => $benchmark, 'runtime' => $runtime, 'skipped' => true, 'reason' => $reason]);
            printf("  %-12s %-11s SKIPPED: %s\n", $benchmark, $runtime, str_replace("\n", ' ', $reason));
        }
        $port++;
    }
}

if (!$skipPingpong) {
    $port = 9011;
    foreach ($runtimes as $runtime) {
        $benchmark = 'pingpong';
        if (!Runtime::isAvailable($runtime)) {
            addRecord($records, $skipped, ['benchmark' => $benchmark, 'runtime' => $runtime, 'skipped' => true, 'reason' => Runtime::unavailableReason($runtime)]);
            continue;
        }
        $server = null;
        try {
            $server = startServer($runtime, $port, $baseDir);
            $error = waitForReady($server);
            if ($error !== '') {
                throw new RuntimeException($error);
            }
            $record = runMicro($benchmark, $runtime, [
                PHP_BINARY,
                $baseDir . '/bin/pingpong-client.php',
                '--port=' . $port,
                '--requests=' . $pingpongRequests,
                '--runtime=' . $runtime,
            ], $baseDir, max($microTimeout, $pingpongRequests * 0.01 + 30.0));
            if (($record['skipped'] ?? false) === true) {
                $record['server_output'] = trim((string) stream_get_contents($server['stderr']));
            }
            $clean = stopServer($server);
            $server = null;
            if (!$clean) {
                $warnings[] = "pingpong/{$runtime}: server process did not exit on SIGTERM";
                $warned['pingpong/' . $runtime] = true;
            }
            $record['port'] = $port;
            addRecord($records, $skipped, $record);
            printf("  %-12s %-11s %s\n", $benchmark, $runtime, ($record['skipped'] ?? false) === true ? 'SKIPPED: ' . $record['reason'] : sprintf('%.4f ms rtt', $record['rtt_ms'] ?? 0));
        } catch (Throwable $e) {
            $serverOutput = '';
            if ($server !== null) {
                $serverOutput = trim((string) @stream_get_contents($server['stderr']));
                stopServer($server);
            }
            $reason = $serverOutput !== '' ? $e->getMessage() . ' | server: ' . $serverOutput : $e->getMessage();
            addRecord($records, $skipped, ['benchmark' => $benchmark, 'runtime' => $runtime, 'skipped' => true, 'reason' => $reason]);
            printf("  %-12s %-11s SKIPPED: %s\n", $benchmark, $runtime, str_replace("\n", ' ', $reason));
        }
        $port++;
    }
}

$leftover = findLeftoverServers();
foreach ($leftover as $entry) {
    $warnings[] = "leftover server process: {$entry}";
}

$report = [
    'started_at' => $startedAt,
    'finished_at' => date(DATE_ATOM),
    'environment' => [
        'php_version' => PHP_VERSION,
        'zts' => PHP_ZTS,
        'opcache_enabled' => ini_get('opcache.enable_cli') === '1',
        'opcache_jit' => ini_get('opcache.jit'),
        'openswoole_loaded' => extension_loaded('openswoole'),
        'wrk' => trim((string) @shell_exec('wrk --version 2>&1 | head -1')),
        'cpu_count' => (int) trim((string) @shell_exec('nproc 2>/dev/null')),
        'load' => sys_getloadavg()[0] ?? null,
    ],
    'config' => [
        'runtimes' => $runtimes,
        'quick' => $quick,
        'duration' => $duration,
        'warmup' => $warmup,
        'threads' => $threads,
        'connections' => $connections,
        'timer_ops' => $timerOps,
        'defer_ops' => $deferOps,
        'coroutines' => $coroutines,
        'rounds' => $rounds,
        'pingpong_requests' => $pingpongRequests,
        'micro_timeout' => $microTimeout,
    ],
    'results' => $records,
    'skipped' => $skipped,
    'warnings' => $warnings,
    'elapsed_seconds' => round(microtime(true) - $startTime, 3),
];

$resultsDir = $baseDir . '/results';
if (!is_dir($resultsDir) && !mkdir($resultsDir, 0775, true) && !is_dir($resultsDir)) {
    fwrite(STDERR, "cannot create results directory: {$resultsDir}\n");
    exit(1);
}
$timestamp = date('Ymd-His');
$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
if (file_put_contents($resultsDir . '/run-' . $timestamp . '.json', $json . PHP_EOL) === false) {
    fwrite(STDERR, "cannot write report\n");
    exit(1);
}
file_put_contents($resultsDir . '/latest.json', $json . PHP_EOL);

echo "\n=== Renesans benchmarks ===\n";
printf("%-14s %-11s %s\n", 'Benchmark', 'Runtime', 'Result');
foreach ($records as $r) {
    if (($r['benchmark'] ?? '') === 'tcp_echo') {
        $value = sprintf('%.2f req/s, avg %.3f ms, p99 %s ms, max %.3f ms', $r['requests_per_sec'], $r['latency_avg_ms'] ?? 0, isset($r['latency_p99_ms']) ? sprintf('%.3f', $r['latency_p99_ms']) : 'n/a', $r['latency_max_ms'] ?? 0);
    } elseif (($r['benchmark'] ?? '') === 'pingpong') {
        $value = sprintf('%.1f req/s, rtt %.4f ms', $r['ops_per_sec'], $r['rtt_ms'] ?? 0);
    } else {
        $value = sprintf('%.0f ops/s (%.4f s, %d ops)', $r['ops_per_sec'], $r['seconds'], $r['ops']);
    }
    printf("%-14s %-11s %s%s\n", $r['benchmark'], $r['runtime'], $value, isset($warned[$r['benchmark'] . '/' . $r['runtime']]) ? ' (see WARN)' : '');
}
foreach ($skipped as $r) {
    printf("%-14s %-11s SKIPPED: %s\n", $r['benchmark'], $r['runtime'], $r['reason']);
}
foreach ($warnings as $warning) {
    echo "WARN  {$warning}\n";
}
echo "\nReport saved to benchmarks/results/latest.json\n";

if ($records === []) {
    fwrite(STDERR, "no benchmark produced a result\n");
    exit(1);
}

exit($leftover !== [] ? 1 : 0);
