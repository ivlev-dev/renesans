<?php

declare(strict_types=1);

use Renesans\Benchmarks\BenchmarkRunner;
use Renesans\Benchmarks\CpuPin;
use Renesans\Benchmarks\Environment;
use Renesans\Benchmarks\PhpCommand;
use Renesans\Benchmarks\ProcessRunner;
use Renesans\Benchmarks\Report;
use Renesans\Benchmarks\Result;
use Renesans\Benchmarks\Runtime;
use Renesans\Benchmarks\WrkBenchmark;

require dirname(__DIR__) . '/vendor/autoload.php';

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
    $command = CpuPin::wrap(PhpCommand::script($script, $args), 0);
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

    if ($port !== null) {
        $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.5);

        if (is_resource($socket)) {
            fclose($socket);

            return '';
        }
    }

    $tail = trim($stderr . "\n" . $stdout);

    return $tail !== '' ? $tail : 'server did not become ready';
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
            usleep(200_000);
            $clean = !proc_get_status($server['process'])['running'];
        }
    }

    @fclose($server['stdout']);
    @fclose($server['stderr']);
    proc_close($server['process']);

    return $clean;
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

      --quick                  quick mode: smaller parameters, 3 repeats instead of 5
      --mode=quick|full        explicit mode (quick/full); --quick is legacy alias
      --duration=10s           wrk duration per round per HTTP/raw server
      --warmup=3s              discarded wrk warmup pass (default: 2s quick, 3s full; 0 disables)
      --repeats=5              measured rounds per scenario (default: 3 quick, 5 full)
      --threads=2              wrk threads
      --connections=100        wrk connections
      --ws-clients=100         WebSocket clients
      --ws-duration=10s        WebSocket echo measured duration per round (>=5s recommended)
      --ws-messages=100        legacy fixed messages per client when ws-duration=0
      --skip-http              skip HTTP section
      --skip-ws                skip WebSocket section
      --skip-tcp               skip raw TCP section
      --timeout=120            child process timeout for loaders
      --require-quiet          fail if load_average/cpu_count is above threshold
      --help                   show help

    Exit codes: 0 = measured, 1 = nothing measured or leftover servers, 2 = bad options.
    TXT;
}

$options = Result::parseOptions($argv);

if (isset($options['help'])) {
    printUsage();
    exit(0);
}

$startTime = microtime(true);
$startedAt = date(DATE_ATOM);
$loadStart = Environment::loadAverages()[0];

try {
    $modeOption = Result::stringOption($options, 'mode', '');
    if ($modeOption !== '' && $modeOption !== 'quick' && $modeOption !== 'full') {
        throw new InvalidArgumentException('Option --mode must be quick or full');
    }
    $quick = isset($options['quick']) || $modeOption === 'quick';
    if ($modeOption === 'full') {
        $quick = false;
    }
    if (isset($options['quick']) && $modeOption === 'full') {
        throw new InvalidArgumentException('--quick and --mode=full conflict');
    }
    $mode = $quick ? 'quick' : 'full';
    $duration = Result::stringOption($options, 'duration', $quick ? '2s' : '10s');
    $durationSeconds = WrkBenchmark::parseDurationSeconds($duration);
    $warmup = Result::stringOption($options, 'warmup', $quick ? '2s' : '3s');
    $repeats = Result::intOption($options, 'repeats', BenchmarkRunner::roundsForMode($mode));
    $threads = Result::intOption($options, 'threads', 2);
    $connections = Result::intOption($options, 'connections', $quick ? 50 : 100);
    $wsClients = Result::intOption($options, 'ws-clients', $quick ? 50 : 100);
    $wsMessages = Result::intOption($options, 'ws-messages', $quick ? 100 : 1000);
    $wsDuration = WrkBenchmark::parseDurationSeconds(Result::stringOption($options, 'ws-duration', $quick ? '5s' : '10s'));
    $childTimeout = (float) Result::stringOption($options, 'timeout', '120');
    $skipHttp = isset($options['skip-http']);
    $skipWs = isset($options['skip-ws']);
    $skipTcp = isset($options['skip-tcp']);

    if ($durationSeconds <= 0.0 || $connections <= 0 || $threads <= 0 || $wsClients <= 0 || ($wsMessages <= 0 && $wsDuration <= 0.0) || $repeats < 1) {
        throw new InvalidArgumentException('Numeric options must be positive');
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n\n");
    printUsage();
    exit(2);
}

if (Environment::requireQuiet(isset($options['require-quiet']), 'run-servers.php')) {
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
        isset($record['ops_per_sec']) ? sprintf('%.0f ops/s (rounds=%d, stdev=%.1f%%)', (float) $record['ops_per_sec'], (int) ($record['rounds'] ?? 1), (float) ($record['stdev_percent'] ?? 0.0)) : '',
    );
}

if (!$skipHttp) {
    echo "=== HTTP/1.1 (wrk, {$duration}, c={$connections}, warmup={$warmup}, repeats={$repeats}) ===\n";
    $httpRuntimes = ['renesans', 'openswoole', 'workerman', 'revolt', 'amphp', 'reactphp', 'roadrunner', 'frankenphp'];
    $modes = ['basic', 'framework'];
    $frameworkProfiles = [
        'renesans' => ['framework_stack' => 'renesans_psr15_router_middleware', 'comparable_framework' => true],
        'amphp' => ['framework_stack' => 'amp_router_middleware', 'comparable_framework' => true],
        'openswoole' => ['framework_stack' => 'minimal_path_check', 'comparable_framework' => false],
        'workerman' => ['framework_stack' => 'minimal_path_check', 'comparable_framework' => false],
        'revolt' => ['framework_stack' => 'minimal_path_check', 'comparable_framework' => false],
        'reactphp' => ['framework_stack' => 'minimal_path_check', 'comparable_framework' => false],
        'roadrunner' => ['framework_stack' => 'minimal_path_check', 'comparable_framework' => false],
        'frankenphp' => ['framework_stack' => 'minimal_path_check', 'comparable_framework' => false],
    ];
    $expectedJson = '{"status":"ok","service":"renesans"}';

    foreach ($httpRuntimes as $runtime) {
        if (!Runtime::isAvailable($runtime)) {
            foreach ($modes as $modeName) {
                $record = ['benchmark' => 'http_' . $modeName, 'runtime' => $runtime, 'skipped' => true, 'reason' => Runtime::unavailableReason($runtime)];
                recordResult($records, $skipped, $record);
            }
            continue;
        }

        $runtimeKey = $runtime === 'revolt' ? 'revolt_raw' : $runtime;

        foreach ($modes as $modeName) {
            $benchmark = 'http_' . $modeName;
            $server = null;

            try {
                $loadBefore = Environment::loadAverages()[0];
                $script = $baseDir . '/bin/servers/http/' . $runtimeKey . '.php';
                $server = startServerScript($script, ['--port=' . $port, '--mode=' . $modeName], $baseDir, $runtime);
                $error = waitForReady($server, 20.0, $port);

                if ($error !== '') {
                    throw new RuntimeException($error);
                }

                $expectedBody = $modeName === 'basic' ? 'OK' : $expectedJson;
                $fields = WrkBenchmark::run('http://127.0.0.1:' . $port . '/', [
                    'mode' => $mode,
                    'duration' => $duration,
                    'warmup' => $warmup,
                    'repeats' => $repeats,
                    'threads' => $threads,
                    'connections' => $connections,
                    'cwd' => $baseDir,
                    'expected_body' => $expectedBody,
                    'before_round' => static function () use ($server): void {
                        if (!proc_get_status($server['process'])['running']) {
                            throw new RuntimeException('server exited before round: ' . trim((string) @stream_get_contents($server['stderr'])));
                        }
                    },
                ]);

                foreach ($fields['warnings'] ?? [] as $warning) {
                    $warnings[] = "{$benchmark}/{$runtime}: {$warning}";
                }
                unset($fields['warnings']);

                $clean = stopServer($server);
                $server = null;

                if (!$clean) {
                    $warnings[] = "{$benchmark}/{$runtime}: server process did not exit on SIGTERM";
                }

                $profile = $modeName === 'framework'
                    ? ($frameworkProfiles[$runtime] ?? ['framework_stack' => 'unknown', 'comparable_framework' => false])
                    : ['framework_stack' => 'minimal_closure', 'comparable_framework' => true];
                $protocolGroup = $modeName === 'framework' && !($profile['comparable_framework'] ?? false)
                    ? 'http_framework_minimal_competitors'
                    : 'http_' . $modeName . '_full';

                recordResult($records, $skipped, $fields + $profile + [
                    'benchmark' => $benchmark,
                    'runtime' => $runtime,
                    'mode' => $modeName,
                    'transport' => 'plaintext',
                    'protocol_group' => $protocolGroup,
                    'port' => $port,
                    'threads' => $threads,
                    'connections' => $connections,
                    'duration' => $duration,
                    'warmup' => $warmup,
                    'tool' => 'wrk',
                    'load_average_start' => $loadBefore,
                    'load_average_end' => Environment::loadAverages()[0],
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
    echo "=== WebSocket echo (clients={$wsClients}, duration={$wsDuration}s, repeats={$repeats}) ===\n";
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
                $loadBefore = Environment::loadAverages()[0];
                $script = $baseDir . '/bin/servers/ws/' . $runtime . '.php';
                $server = startServerScript($script, ['--port=' . $port], $baseDir, $runtime);
                $error = waitForReady($server, 20.0, $port);

                if ($error !== '') {
                    throw new RuntimeException($error);
                }

                $roundRecords = [];
                for ($repeat = 0; $repeat < $repeats; $repeat++) {
                    $loaderArgs = [
                        '--port=' . $port,
                        '--server=' . $runtime,
                        '--clients=' . $wsClients,
                        '--messages=' . ($wsDuration > 0.0 ? 0 : $wsMessages),
                        '--warmup=3',
                    ];
                    if ($wsDuration > 0.0) {
                        $loaderArgs[] = '--duration=' . $wsDuration;
                    }
                    $result = ProcessRunner::run(
                        CpuPin::wrap(PhpCommand::script($baseDir . '/bin/ws-load-' . $clientKind . '.php', $loaderArgs), 1),
                        $baseDir,
                        max($childTimeout, $wsDuration + 60.0),
                    );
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

                    $roundRecords[] = $decoded;
                }

                $clean = stopServer($server);
                $server = null;

                if (!$clean) {
                    $warnings[] = "{$benchmark}/{$runtime}: server process did not exit on SIGTERM";
                }

                $complete = array_values(array_filter($roundRecords, static fn (array $record): bool => ($record['skipped'] ?? false) !== true));
                $decoded = $complete === [] ? $roundRecords[0] : BenchmarkRunner::aggregate($complete, $benchmark, $runtime, $mode);

                if (($decoded['skipped'] ?? false) === true) {
                    $decoded['benchmark'] = $benchmark;
                    $decoded['runtime'] = $runtime;
                    recordResult($records, $skipped, $decoded);
                } else {
                    $decoded['benchmark'] = $benchmark;
                    $decoded['runtime'] = $runtime;
                    $decoded['client'] = $clientKind;
                    $decoded['client_kind'] = $clientKind;
                    $decoded['client_independent'] = $clientKind === 'openswoole';
                    $decoded['scenario'] = $clientKind === 'openswoole' ? 'ws_echo_external_client' : 'ws_echo_client_server_self';
                    $decoded['ws_clients'] = $wsClients;
                    $decoded['ws_messages'] = $wsMessages;
                    $decoded['ws_duration'] = $wsDuration;
                    $decoded['warmup_iterations'] = $wsClients * 3;
                    $decoded['port'] = $port;
                    $decoded['load_average_start'] = $loadBefore;
                    $decoded['load_average_end'] = Environment::loadAverages()[0];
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
    echo "=== Raw TCP echo (wrk, {$duration}, c={$connections}, repeats={$repeats}) ===\n";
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
            $loadBefore = Environment::loadAverages()[0];
            $script = $baseDir . '/bin/servers/' . $runtime . '.php';
            $server = startServerScript($script, ['--port=' . $port], $baseDir, $runtime);
            $error = waitForReady($server, 20.0, $port);

            if ($error !== '') {
                throw new RuntimeException($error);
            }

            $fields = WrkBenchmark::run('http://127.0.0.1:' . $port . '/', [
                'mode' => $mode,
                'duration' => $duration,
                'warmup' => $warmup,
                'repeats' => $repeats,
                'threads' => $threads,
                'connections' => $connections,
                'cwd' => $baseDir,
                'expected_body' => 'OK',
                'before_round' => static function () use ($server): void {
                    if (!proc_get_status($server['process'])['running']) {
                        throw new RuntimeException('server exited before round: ' . trim((string) @stream_get_contents($server['stderr'])));
                    }
                },
            ]);

            foreach ($fields['warnings'] ?? [] as $warning) {
                $warnings[] = "{$benchmark}/{$runtime}: {$warning}";
            }
            unset($fields['warnings']);

            $clean = stopServer($server);
            $server = null;

            if (!$clean) {
                $warnings[] = "{$benchmark}/{$runtime}: server process did not exit on SIGTERM";
            }

            recordResult($records, $skipped, $fields + [
                'benchmark' => $benchmark,
                'runtime' => $runtime,
                'transport' => 'plaintext',
                'port' => $port,
                'threads' => $threads,
                'connections' => $connections,
                'duration' => $duration,
                'warmup' => $warmup,
                'tool' => 'wrk',
                'load_average_start' => $loadBefore,
                'load_average_end' => Environment::loadAverages()[0],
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
    'started_at' => $startedAt,
    'config' => [
        'duration' => $duration,
        'warmup' => $warmup,
        'repeats' => $repeats,
        'threads' => $threads,
        'connections' => $connections,
        'ws_clients' => $wsClients,
        'ws_messages' => $wsMessages,
        'ws_duration' => $wsDuration,
        'protocol_group_note' => 'HTTP framework mode has separate full PSR-15/Amp framework group and minimal path-check competitor group; TLS is a separate group',
    ],
    'environment' => [
        'protobuf' => phpversion('protobuf') ?: null,
    ] + Environment::childProcessProfile(),
    'records' => $records,
    'skipped' => $skipped,
    'warnings' => $warnings,
    'leftover_servers' => $leftover,
];

$report = Report::finalize($report, $startedAt, $startTime, $quick, $mode, $loadStart);
$resultsDir = $baseDir . '/results';

try {
    $runFile = Report::save($resultsDir, 'servers-latest.json', 'servers', $report);
} catch (Throwable $e) {
    fwrite(STDERR, "cannot write report: {$e->getMessage()}\n");
    exit(1);
}

echo "\n=== Server benchmarks summary ===\n";
printf("%-24s %-12s %s\n", 'Benchmark', 'Runtime', 'Result');

foreach ($records as $record) {
    if (str_starts_with((string) $record['benchmark'], 'ws_echo')) {
        printf("%-24s %-12s %.0f msg/s (rtt avg %.3f ms, p99 %.3f ms, errors %d, client_independent=%s)\n", $record['benchmark'], $record['runtime'], $record['ops_per_sec'], $record['rtt_avg_ms'], $record['rtt_p99_ms'], $record['errors'], !empty($record['client_independent']) ? 'yes' : 'no');
    } else {
        printf("%-24s %-12s %.0f req/s (p50 %.3f ms, p99 %.3f ms, errors %d)\n", $record['benchmark'], $record['runtime'], $record['ops_per_sec'], $record['latency_p50_ms'] ?? 0.0, $record['latency_p99_ms'] ?? 0.0, (int) ($record['errors'] ?? 0));
    }
}

if ($warnings !== []) {
    echo "\nWarnings:\n";
    foreach ($warnings as $warning) {
        echo " - {$warning}\n";
    }
}

if (!empty($report['environment']['noisy'])) {
    echo "WARN  noisy host: " . ($report['environment']['noisy_reason'] ?? 'load_average/cpu_count above threshold') . "\n";
}

echo "\nReport saved to benchmarks/results/servers-latest.json ({$runFile})\n";

if ($records === [] || $leftover !== []) {
    exit(1);
}

exit(0);
