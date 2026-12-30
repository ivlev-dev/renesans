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
    $result = ProcessRunner::run($command, $baseDir, $timeout);
    $lines = array_values(array_filter(array_map('trim', explode("\n", $result['stdout'])), static fn (string $line): bool => $line !== ''));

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
    $command = CpuPin::wrap(PhpCommand::script($baseDir . '/bin/servers/' . $runtime . '.php', ['--port=' . $port]), 0);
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
      --quick               quick mode: smaller parameters, 3 repeats instead of 5
      --mode=quick|full     explicit mode (quick/full); --quick is legacy alias
      --duration=10s        wrk duration per round per server
      --warmup=3s           discarded wrk warmup pass (default: 2s quick, 3s full; 0 disables)
      --repeats=5           measured rounds per scenario (default: 3 quick, 5 full)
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
      --require-quiet       fail if load_average/cpu_count is above threshold
      --help                this text

    Exit codes: 0 = measured something, 1 = nothing measured or leftover processes, 2 = bad options.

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
    $runtimes = Runtime::fromOption(isset($options['runtimes']) && $options['runtimes'] !== true ? (string) $options['runtimes'] : null);
    $duration = Result::stringOption($options, 'duration', $quick ? '2s' : '10s');
    $warmup = Result::stringOption($options, 'warmup', $quick ? '2s' : '3s');
    $repeats = Result::intOption($options, 'repeats', BenchmarkRunner::roundsForMode($mode));
    $threads = Result::intOption($options, 'threads', 2);
    $connections = Result::intOption($options, 'connections', $quick ? 50 : 100);
    $timerOps = Result::intOption($options, 'timer-ops', $quick ? 20_000 : 100_000);
    $deferOps = Result::intOption($options, 'defer-ops', $quick ? 100_000 : 1_000_000);
    $coroutines = Result::intOption($options, 'coroutines', $quick ? 200 : 1_000);
    $rounds = Result::intOption($options, 'rounds', $quick ? 50 : 100);
    $pingpongRequests = Result::intOption($options, 'pingpong-requests', $quick ? 2_000 : 10_000);
    $microTimeout = (float) Result::intOption($options, 'timeout', $quick ? 60 : 300);

    if ($repeats < 1 || $threads < 1 || $connections < 1) {
        throw new InvalidArgumentException('Numeric options must be positive');
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n\n");
    printUsage();
    exit(2);
}

WrkBenchmark::parseDurationSeconds($duration);
if ($warmup !== '0') {
    WrkBenchmark::parseDurationSeconds($warmup);
}

if (Environment::requireQuiet(isset($options['require-quiet']), 'run-all.php')) {
    exit(2);
}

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

        $script = $benchmark === 'timer_cancel' ? 'timer' : $benchmark;
        $baseArgs = $benchmark === 'coroutine'
            ? ['--runtime=' . $runtime, '--coroutines=' . $coroutines, '--rounds=' . $rounds]
            : ($benchmark === 'defer'
                ? ['--runtime=' . $runtime, '--ops=' . $deferOps]
                : ['--runtime=' . $runtime, '--ops=' . $timerOps]);

        if ($benchmark === 'timer_cancel') {
            $baseArgs[] = '--mode=cancel';
        }

        $warmupArgs = match ($benchmark) {
            'coroutine' => ['--runtime=' . $runtime, '--coroutines=' . min($coroutines, 100), '--rounds=' . min($rounds, 10)],
            'defer' => ['--runtime=' . $runtime, '--ops=' . min($deferOps, 100_000)],
            'timer_cancel' => ['--runtime=' . $runtime, '--ops=' . min($timerOps, 5_000), '--mode=cancel'],
            default => ['--runtime=' . $runtime, '--ops=' . min($timerOps, 5_000)],
        };
        $warmupCommand = CpuPin::wrap(PhpCommand::script($baseDir . '/bin/' . $script . '.php', $warmupArgs), 1);
        $warmupRecord = runMicro($benchmark, $runtime, $warmupCommand, $baseDir, $microTimeout);
        $warmupSeconds = (float) (($warmupRecord['seconds'] ?? 0.0));
        $warmupIterations = (int) ($warmupRecord['ops'] ?? 0);

        $roundRecords = [];
        for ($repeat = 0; $repeat < $repeats; $repeat++) {
            $loadBefore = Environment::loadAverages()[0];
            $command = CpuPin::wrap(PhpCommand::script($baseDir . '/bin/' . $script . '.php', $baseArgs), 1);
            $record = runMicro($benchmark, $runtime, $command, $baseDir, $microTimeout);
            $record['load_average_start'] = $loadBefore;
            $record['load_average_end'] = Environment::loadAverages()[0];
            $roundRecords[] = $record;
        }

        $complete = array_values(array_filter($roundRecords, static fn (array $record): bool => ($record['skipped'] ?? false) !== true));
        $record = $complete === []
            ? $roundRecords[0]
            : BenchmarkRunner::aggregate($complete, $benchmark, $runtime, $mode);
        if ($complete !== []) {
            $record['warmup_iterations'] = $warmupIterations;
            $record['warmup_seconds'] = round($warmupSeconds, 6);
            $record['warmup_mode'] = 'separate reduced-operations child process';
        }
        addRecord($records, $skipped, $record);
        printf(
            "  %-12s %-11s %s\n",
            $benchmark,
            $runtime,
            ($record['skipped'] ?? false) === true
                ? 'SKIPPED: ' . ($record['reason'] ?? 'no reason')
                : sprintf('%.0f ops/s (rounds=%d, stdev=%.1f%%)', $record['ops_per_sec'] ?? 0, $record['rounds'] ?? 1, $record['stdev_percent'] ?? 0.0),
        );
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
            $loadBefore = Environment::loadAverages()[0];
            $server = startServer($runtime, $port, $baseDir);
            $error = waitForReady($server);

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

            if (($fields['requests_per_sec'] ?? null) === null) {
                throw new RuntimeException('failed to measure tcp_echo');
            }

            foreach ($fields['warnings'] ?? [] as $warning) {
                $warnings[] = "tcp_echo/{$runtime}: {$warning}";
                $warned['tcp_echo/' . $runtime] = true;
            }
            unset($fields['warnings']);

            $clean = stopServer($server);
            $server = null;

            if (!$clean) {
                $warnings[] = "tcp_echo/{$runtime}: server process did not exit on SIGTERM";
                $warned['tcp_echo/' . $runtime] = true;
            }

            addRecord($records, $skipped, $fields + [
                'benchmark' => $benchmark,
                'runtime' => $runtime,
                'port' => $port,
                'threads' => $threads,
                'connections' => $connections,
                'duration' => $duration,
                'warmup' => $warmup,
                'tool' => 'wrk',
                'load_average_start' => $loadBefore,
                'load_average_end' => Environment::loadAverages()[0],
            ]);
            printf("  %-12s %-11s %.0f req/s (rounds=%d, p99=%.3f ms)\n", $benchmark, $runtime, $fields['requests_per_sec'], $fields['rounds'], $fields['latency_p99_ms'] ?? 0.0);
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

            $baseClientCommand = CpuPin::wrap(PhpCommand::script($baseDir . '/bin/pingpong-client.php', [
                '--port=' . $port,
                '--requests=' . $pingpongRequests,
                '--runtime=' . $runtime,
            ]), 1);
            $warmupCommand = CpuPin::wrap(PhpCommand::script($baseDir . '/bin/pingpong-client.php', [
                '--port=' . $port,
                '--requests=' . min(500, max(10, intdiv($pingpongRequests, 20))),
                '--runtime=' . $runtime,
            ]), 1);
            $warmupRecord = runMicro($benchmark, $runtime, $warmupCommand, $baseDir, max($microTimeout, 60.0));

            $roundRecords = [];
            for ($repeat = 0; $repeat < $repeats; $repeat++) {
                $loadBefore = Environment::loadAverages()[0];
                $record = runMicro($benchmark, $runtime, $baseClientCommand, $baseDir, max($microTimeout, $pingpongRequests * 0.01 + 30.0));
                $record['load_average_start'] = $loadBefore;
                $record['load_average_end'] = Environment::loadAverages()[0];
                $roundRecords[] = $record;
            }

            $complete = array_values(array_filter($roundRecords, static fn (array $record): bool => ($record['skipped'] ?? false) !== true));
            $record = $complete === [] ? $roundRecords[0] : BenchmarkRunner::aggregate($complete, $benchmark, $runtime, $mode);
            if ($complete !== []) {
                $record['warmup_iterations'] = (int) ($warmupRecord['ops'] ?? 0);
                $record['warmup_seconds'] = (float) ($warmupRecord['seconds'] ?? 0.0);
                $record['warmup_mode'] = 'separate reduced-requests child process';
            }
            $clean = stopServer($server);
            $server = null;

            if (!$clean) {
                $warnings[] = "pingpong/{$runtime}: server process did not exit on SIGTERM";
                $warned['pingpong/' . $runtime] = true;
            }

            $record['port'] = $port;
            addRecord($records, $skipped, $record);
            printf("  %-12s %-11s %s\n", $benchmark, $runtime, ($record['skipped'] ?? false) === true ? 'SKIPPED: ' . $record['reason'] : sprintf('%.4f ms rtt (rounds=%d, p99=%.4f ms)', $record['rtt_ms'] ?? 0, $record['rounds'] ?? 1, $record['rtt_p99_ms'] ?? 0));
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
    'environment' => [
        'openswoole_loaded' => extension_loaded('openswoole'),
    ] + Environment::childProcessProfile(),
    'config' => [
        'runtimes' => $runtimes,
        'duration' => $duration,
        'warmup' => $warmup,
        'repeats' => $repeats,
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
];

$report = Report::finalize($report, $startedAt, $startTime, $quick, $mode, $loadStart);
$resultsDir = $baseDir . '/results';

try {
    $runFile = Report::save($resultsDir, 'latest.json', 'run', $report);
} catch (Throwable $e) {
    fwrite(STDERR, "cannot write report: {$e->getMessage()}\n");
    exit(1);
}

echo "\n=== Renesans benchmarks ===\n";
printf("%-14s %-11s %s\n", 'Benchmark', 'Runtime', 'Result');

foreach ($records as $record) {
    if (($record['benchmark'] ?? '') === 'tcp_echo') {
        $value = sprintf(
            '%.2f req/s, avg %.3f ms, p99 %.3f ms, max %.3f ms, stdev %.1f%%',
            $record['requests_per_sec'],
            $record['latency_avg_ms'] ?? 0,
            $record['latency_p99_ms'] ?? 0,
            $record['latency_max_ms'] ?? 0,
            $record['stdev_percent'] ?? 0,
        );
    } elseif (($record['benchmark'] ?? '') === 'pingpong') {
        $value = sprintf('%.1f req/s, rtt %.4f ms, p99 %.4f ms', $record['ops_per_sec'], $record['rtt_ms'] ?? 0, $record['rtt_p99_ms'] ?? 0);
    } else {
        $value = sprintf('%.0f ops/s (%.4f s, %d ops, rounds=%d)', $record['ops_per_sec'], $record['seconds'], $record['ops'], $record['rounds'] ?? 1);
    }

    printf("%-14s %-11s %s%s\n", $record['benchmark'], $record['runtime'], $value, isset($warned[$record['benchmark'] . '/' . $record['runtime']]) ? ' (see WARN)' : '');
}

foreach ($skipped as $entry) {
    printf("%-14s %-11s SKIPPED: %s\n", $entry['benchmark'], $entry['runtime'], $entry['reason']);
}

foreach ($warnings as $warning) {
    echo "WARN  {$warning}\n";
}

if (!empty($report['environment']['noisy'])) {
    echo "WARN  noisy host: " . ($report['environment']['noisy_reason'] ?? 'load_average/cpu_count above threshold') . "\n";
}

echo "\nReport saved to benchmarks/results/latest.json ({$runFile})\n";

if ($records === []) {
    fwrite(STDERR, "no benchmark produced a result\n");
    exit(1);
}

exit($leftover !== [] ? 1 : 0);
