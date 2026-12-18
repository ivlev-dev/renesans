<?php

declare(strict_types=1);

use Renesans\Benchmarks\Result;
use Renesans\Benchmarks\Runtime;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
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
    $exit = proc_get_status($process)['exitcode'];
    proc_close($process);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'timed_out' => $timedOut];
}

/**
 * @param list<string> $args
 * @return array{process: resource, stdout: resource, stderr: resource, runtime: string}
 */
function startServerScript(string $script, array $args, string $baseDir, string $label): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $command = array_merge([PHP_BINARY, $script], $args);
    $process = proc_open($command, $descriptors, $pipes, $baseDir);

    if (!is_resource($process)) {
        throw new RuntimeException('failed to start server process');
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    return ['process' => $process, 'stdout' => $pipes[1], 'stderr' => $pipes[2], 'runtime' => $label];
}

/**
 * @param array{process: resource, stdout: resource, stderr: resource, runtime: string} $server
 */
function waitForReady(array $server, float $timeout = 20.0, ?int $port = null): string
{
    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + $timeout;

    while (microtime(true) < $deadline) {
        if ($port !== null) {
            $probe = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.05);
            if (is_resource($probe)) {
                fclose($probe);

                return '';
            }
        }

        $read = [$server['stdout'], $server['stderr']];
        $write = null;
        $except = null;
        $ready = @stream_select($read, $write, $except, 0, 100_000);

        if ($ready !== false && $ready > 0) {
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

    return (float) $m[1] * match ($m[2] ?? 's') {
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
        $fields['ops_per_sec'] = (float) $m[1];
    }

    if (preg_match('/(\d+) requests in/', $output, $m)) {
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
            if (
                str_contains($arg, '/bin/servers/')
                || str_contains($arg, 'bin/servers/http/')
                || str_contains($arg, 'bin/servers/ws/')
                || str_contains($arg, 'renesans-bench-rr-')
                || str_contains($arg, 'renesans-bench-frankenphp-')
            ) {
                $found[] = $pid . ':' . basename($arg);
                break;
            }
        }
    }

    return $found;
}

function printUsage(): void
{
    echo <<<'TXT'
    Usage: php bin/run-servers.php [options]

      --quick                  small parameters (~1.5 minute) instead of full run
      --duration=2s            wrk duration per HTTP/raw server
      --threads=2              wrk threads
      --connections=50         wrk connections
      --ws-clients=20          WebSocket clients
      --ws-messages=100        messages per WebSocket client (per loader phase)
      --skip-http              skip HTTP section
      --skip-ws                skip WebSocket section
      --skip-tcp               skip raw TCP section
      --timeout=120            child process timeout for loaders
      --help                   show help

    Exit codes: 0 = measured, 1 = nothing measured or leftover servers, 2 = bad options.
    TXT;
}

$options = Result::parseOptions($argv);

if (isset($options['help'])) {
    printUsage();
    exit(0);
}

$quick = isset($options['quick']);

try {
    $duration = Result::stringOption($options, 'duration', $quick ? '2s' : '10s');
    $durationSeconds = durationSeconds($duration);
    $threads = Result::intOption($options, 'threads', 2);
    $connections = Result::intOption($options, 'connections', $quick ? 50 : 100);
    $wsClients = Result::intOption($options, 'ws-clients', $quick ? 20 : 50);
    $wsMessages = Result::intOption($options, 'ws-messages', $quick ? 100 : 1000);
    $childTimeout = (float) Result::stringOption($options, 'timeout', '120');
    $skipHttp = isset($options['skip-http']);
    $skipWs = isset($options['skip-ws']);
    $skipTcp = isset($options['skip-tcp']);

    if ($durationSeconds <= 0.0 || $connections <= 0 || $threads <= 0 || $wsClients <= 0 || $wsMessages <= 0) {
        throw new InvalidArgumentException('Numeric options must be positive');
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n\n");
    printUsage();
    exit(2);
}

$baseDir = dirname(__DIR__);
$records = [];
$skipped = [];
$warnings = [];
$port = 9101;

function recordResult(array &$records, array &$skipped, array $record): void
{
    if (($record['skipped'] ?? false) === true) {
        $skipped[] = $record;
        printf("  %-24s %-12s SKIPPED: %s\n", (string) ($record['benchmark'] ?? '?'), (string) ($record['runtime'] ?? '?'), (string) ($record['reason'] ?? 'skipped'));
        return;
    }

    $records[] = $record;
    printf(
        "  %-24s %-12s %s\n",
        (string) $record['benchmark'],
        (string) $record['runtime'],
        isset($record['ops_per_sec']) ? sprintf('%.0f ops/s', (float) $record['ops_per_sec']) : '',
    );
}

if (!$skipHttp) {
    echo "=== HTTP/1.1 (wrk, {$duration}, c={$connections}) ===\n";
    $httpRuntimes = ['renesans', 'openswoole', 'workerman', 'revolt', 'amphp', 'reactphp', 'roadrunner', 'frankenphp'];
    $modes = ['basic', 'framework'];

    foreach ($httpRuntimes as $runtime) {
        if (!Runtime::isAvailable($runtime)) {
            foreach ($modes as $mode) {
                $record = ['benchmark' => 'http_' . $mode, 'runtime' => $runtime, 'skipped' => true, 'reason' => Runtime::unavailableReason($runtime)];
                recordResult($records, $skipped, $record);
            }
            continue;
        }

        $runtimeKey = $runtime === 'revolt' ? 'revolt_raw' : $runtime;

        foreach ($modes as $mode) {
            $benchmark = 'http_' . $mode;
            $server = null;

            try {
                $script = $baseDir . '/bin/servers/http/' . $runtimeKey . '.php';
                $server = startServerScript($script, ['--port=' . $port, '--mode=' . $mode], $baseDir, $runtime);
                $error = waitForReady($server, 20.0, $port);

                if ($error !== '') {
                    throw new RuntimeException($error);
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

                foreach ($parsed['warnings'] as $warning) {
                    $warnings[] = "{$benchmark}/{$runtime}: {$warning}";
                }

                $clean = stopServer($server);
                $server = null;

                if (!$clean) {
                    $warnings[] = "{$benchmark}/{$runtime}: server process did not exit on SIGTERM";
                }

                recordResult($records, $skipped, $parsed['fields'] + [
                    'benchmark' => $benchmark,
                    'runtime' => $runtime,
                    'mode' => $mode,
                    'port' => $port,
                    'threads' => $threads,
                    'connections' => $connections,
                    'duration' => $duration,
                    'tool' => 'wrk',
                ]);
            } catch (Throwable $e) {
                $serverOutput = '';

                if ($server !== null) {
                    $serverOutput = trim((string) @stream_get_contents($server['stderr']));
                    stopServer($server);
                }

                $reason = $serverOutput !== '' ? $e->getMessage() . ' | server: ' . $serverOutput : $e->getMessage();
                recordResult($records, $skipped, ['benchmark' => $benchmark, 'runtime' => $runtime, 'skipped' => true, 'reason' => $reason]);
            }

            $port++;
        }
    }
}

if (!$skipWs) {
    echo "=== WebSocket echo ===\n";
    $wsServers = ['renesans', 'openswoole', 'workerman', 'amphp', 'reactphp', 'roadrunner', 'frankenphp'];
    $wsClientsKinds = ['openswoole', 'renesans'];
    $wsUnsupported = [
        'reactphp' => 'ReactPHP has no official WebSocket server in this benchmark scope',
        'roadrunner' => 'RoadRunner HTTP plugin does not provide an in-process WebSocket echo server',
        'frankenphp' => 'FrankenPHP worker mode is HTTP request/response and does not expose a WebSocket echo server',
    ];

    foreach ($wsServers as $runtime) {
        if (isset($wsUnsupported[$runtime])) {
            foreach ($wsClientsKinds as $clientKind) {
                recordResult($records, $skipped, ['benchmark' => 'ws_echo_' . $clientKind, 'runtime' => $runtime, 'skipped' => true, 'reason' => $wsUnsupported[$runtime]]);
            }
            continue;
        }

        if (!Runtime::isAvailable($runtime)) {
            foreach ($wsClientsKinds as $clientKind) {
                recordResult($records, $skipped, ['benchmark' => 'ws_echo_' . $clientKind, 'runtime' => $runtime, 'skipped' => true, 'reason' => Runtime::unavailableReason($runtime)]);
            }
            continue;
        }

        foreach ($wsClientsKinds as $clientKind) {
            $benchmark = 'ws_echo_' . $clientKind;
            $server = null;

            try {
                $script = $baseDir . '/bin/servers/ws/' . $runtime . '.php';
                $server = startServerScript($script, ['--port=' . $port], $baseDir, $runtime);
                $error = waitForReady($server, 20.0, $port);

                if ($error !== '') {
                    throw new RuntimeException($error);
                }

                $result = runProcess([
                    PHP_BINARY,
                    $baseDir . '/bin/ws-load-' . $clientKind . '.php',
                    '--port=' . $port,
                    '--server=' . $runtime,
                    '--clients=' . $wsClients,
                    '--messages=' . $wsMessages,
                ], $baseDir, $childTimeout);

                $decoded = null;

                foreach (array_reverse(array_filter(array_map('trim', explode("\n", $result['stdout'])), static fn (string $line): bool => $line !== '')) as $line) {
                    $candidate = json_decode($line, true);
                    if (is_array($candidate)) {
                        $decoded = $candidate;
                        break;
                    }
                }

                if (!is_array($decoded)) {
                    $reason = trim($result['stderr']);

                    if ($reason === '') {
                        $reason = "loader exited with code {$result['exit']} without JSON output";
                    }

                    throw new RuntimeException($reason);
                }

                $clean = stopServer($server);
                $server = null;

                if (!$clean) {
                    $warnings[] = "{$benchmark}/{$runtime}: server process did not exit on SIGTERM";
                }

                if (($decoded['skipped'] ?? false) === true) {
                    $decoded['benchmark'] = $benchmark;
                    $decoded['runtime'] = $runtime;
                    recordResult($records, $skipped, $decoded);
                } else {
                    $decoded['benchmark'] = $benchmark;
                    $decoded['runtime'] = $runtime;
                    $decoded['client'] = $clientKind;
                    $decoded['ws_clients'] = $wsClients;
                    $decoded['ws_messages'] = $wsMessages;
                    $decoded['port'] = $port;
                    recordResult($records, $skipped, $decoded);
                }
            } catch (Throwable $e) {
                $serverOutput = '';

                if ($server !== null) {
                    $serverOutput = trim((string) @stream_get_contents($server['stderr']));
                    stopServer($server);
                }

                $reason = $serverOutput !== '' ? $e->getMessage() . ' | server: ' . $serverOutput : $e->getMessage();
                recordResult($records, $skipped, ['benchmark' => $benchmark, 'runtime' => $runtime, 'skipped' => true, 'reason' => $reason]);
            }

            $port++;
        }
    }
}

if (!$skipTcp) {
    echo "=== Raw TCP echo (wrk, {$duration}, c={$connections}) ===\n";
    $tcpRuntimes = ['renesans', 'revolt', 'workerman', 'openswoole', 'amphp', 'reactphp', 'roadrunner', 'frankenphp'];
    $tcpUnsupported = [
        'roadrunner' => 'RoadRunner is a Go HTTP application server, not an event-loop raw TCP fixture',
        'frankenphp' => 'FrankenPHP is a Caddy-based HTTP application server, not an event-loop raw TCP fixture',
    ];

    foreach ($tcpRuntimes as $runtime) {
        $benchmark = 'tcp_raw';

        if (isset($tcpUnsupported[$runtime])) {
            recordResult($records, $skipped, ['benchmark' => $benchmark, 'runtime' => $runtime, 'skipped' => true, 'reason' => $tcpUnsupported[$runtime]]);
            continue;
        }

        if (!Runtime::isAvailable($runtime)) {
            recordResult($records, $skipped, ['benchmark' => $benchmark, 'runtime' => $runtime, 'skipped' => true, 'reason' => Runtime::unavailableReason($runtime)]);
            continue;
        }

        $server = null;

        try {
            $script = $baseDir . '/bin/servers/' . $runtime . '.php';
            $server = startServerScript($script, ['--port=' . $port], $baseDir, $runtime);
            $error = waitForReady($server, 20.0, $port);

            if ($error !== '') {
                throw new RuntimeException($error);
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

            foreach ($parsed['warnings'] as $warning) {
                $warnings[] = "{$benchmark}/{$runtime}: {$warning}";
            }

            $clean = stopServer($server);
            $server = null;

            if (!$clean) {
                $warnings[] = "{$benchmark}/{$runtime}: server process did not exit on SIGTERM";
            }

            recordResult($records, $skipped, $parsed['fields'] + [
                'benchmark' => $benchmark,
                'runtime' => $runtime,
                'port' => $port,
                'threads' => $threads,
                'connections' => $connections,
                'duration' => $duration,
                'tool' => 'wrk',
            ]);
        } catch (Throwable $e) {
            $serverOutput = '';

            if ($server !== null) {
                $serverOutput = trim((string) @stream_get_contents($server['stderr']));
                stopServer($server);
            }

            $reason = $serverOutput !== '' ? $e->getMessage() . ' | server: ' . $serverOutput : $e->getMessage();
            recordResult($records, $skipped, ['benchmark' => $benchmark, 'runtime' => $runtime, 'skipped' => true, 'reason' => $reason]);
        }

        $port++;
    }
}

$leftover = findLeftoverServers();

foreach ($leftover as $entry) {
    $warnings[] = 'leftover server process: ' . $entry;
}

$report = [
    'started_at' => date(DATE_ATOM),
    'config' => [
        'quick' => $quick,
        'duration' => $duration,
        'threads' => $threads,
        'connections' => $connections,
        'ws_clients' => $wsClients,
        'ws_messages' => $wsMessages,
    ],
    'environment' => [
        'php' => PHP_VERSION,
        'openswoole' => phpversion('openswoole') ?: null,
        'protobuf' => phpversion('protobuf') ?: null,
        'roadrunner' => is_executable(Runtime::roadRunnerBinary())
            ? trim((string) @shell_exec(escapeshellarg(Runtime::roadRunnerBinary()) . ' --version 2>&1 | head -1'))
            : null,
        'frankenphp' => is_executable(Runtime::frankenPhpBinary())
            ? trim((string) @shell_exec(escapeshellarg(Runtime::frankenPhpBinary()) . ' version 2>&1 | head -1'))
            : null,
    ],
    'records' => $records,
    'skipped' => $skipped,
    'warnings' => $warnings,
    'leftover_servers' => $leftover,
];

$resultsDir = $baseDir . '/results';

if (!is_dir($resultsDir)) {
    @mkdir($resultsDir, 0777, true);
}

$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
file_put_contents($resultsDir . '/servers-latest.json', $json);
file_put_contents($resultsDir . '/servers-' . date('Ymd-His') . '.json', $json);

echo "\n=== Server benchmarks summary ===\n";
printf("%-24s %-12s %s\n", 'Benchmark', 'Runtime', 'Result');

foreach ($records as $record) {
    if (str_starts_with((string) $record['benchmark'], 'ws_echo')) {
        printf("%-24s %-12s %.0f msg/s (rtt avg %.3f ms, p99 %.3f ms, errors %d)\n", $record['benchmark'], $record['runtime'], $record['ops_per_sec'], $record['rtt_avg_ms'], $record['rtt_p99_ms'], $record['errors']);
    } else {
        printf("%-24s %-12s %.0f req/s (p50 %.3f ms, p99 %.3f ms)\n", $record['benchmark'], $record['runtime'], $record['ops_per_sec'], $record['latency_p50_ms'] ?? 0.0, $record['latency_p99_ms'] ?? 0.0);
    }
}

if ($warnings !== []) {
    echo "\nWarnings:\n";
    foreach ($warnings as $warning) {
        echo " - {$warning}\n";
    }
}

echo "\nReport saved to benchmarks/results/servers-latest.json\n";

if ($records === [] || $leftover !== []) {
    exit(1);
}

exit(0);
