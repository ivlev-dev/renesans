<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/vendor/autoload.php';

use Renesans\Benchmarks\Result;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;
use Time\Duration;
use function Renesans\Coroutine\async;

/**
 * @param list<string> $command
 * @return array{exit:int,stdout:string,stderr:string}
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
        return ['exit' => 1, 'stdout' => '', 'stderr' => 'failed to start process'];
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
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
            proc_terminate($process, SIGKILL);
            $stderr .= "\n[runner] timeout after {$timeout}s";
            break;
        }
    }

    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_get_status($process)['exitcode'];
    proc_close($process);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
}

/**
 * @param list<string> $args
 * @return array{process: resource, stdout: resource, stderr: resource}
 */
function startServer(array $args, string $baseDir): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $command = array_merge([PHP_BINARY, $baseDir . '/bin/servers/http/renesans.php'], $args);
    $process = proc_open($command, $descriptors, $pipes, $baseDir);

    if (!is_resource($process)) {
        throw new RuntimeException('Failed to start benchmark HTTP server');
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    return ['process' => $process, 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
}

/**
 * @param array{process: resource, stdout: resource, stderr: resource} $server
 */
function waitForServer(array $server, float $timeout = 15.0): void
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
                        return;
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

    throw new RuntimeException('HTTP server did not become ready: ' . trim($stderr . "\n" . $stdout));
}

/**
 * @param array{process: resource, stdout: resource, stderr: resource} $server
 */
function stopServer(array $server): void
{
    $status = proc_get_status($server['process']);

    if ($status['running']) {
        proc_terminate($server['process'], SIGTERM);
        $deadline = microtime(true) + 5.0;

        while (microtime(true) < $deadline) {
            if (!proc_get_status($server['process'])['running']) {
                break;
            }

            usleep(50_000);
        }

        if (proc_get_status($server['process'])['running']) {
            proc_terminate($server['process'], SIGKILL);
            usleep(200_000);
        }
    }

    @fclose($server['stdout']);
    @fclose($server['stderr']);
    proc_close($server['process']);
}

function awaitFuture(Future $future, EventLoop $loop): mixed
{
    while (!$future->isSettled()) {
        $loop->runOnce(Duration::fromMilliseconds(10));
    }

    return $future->await();
}

/**
 * @param list<float> $rtts
 * @return array{seconds:float,ops_per_sec:float,rtt_avg_ms:float,rtt_p50_ms:float,rtt_p99_ms:float,total:int}
 */
function summarize(array $rtts, float $seconds, int $errors): array
{
    sort($rtts, SORT_NUMERIC);
    $count = count($rtts);
    $avg = $count > 0 ? array_sum($rtts) / $count : 0.0;
    $p50 = $count > 0 ? $rtts[(int) floor(($count - 1) * 0.50)] : 0.0;
    $p99 = $count > 0 ? $rtts[(int) floor(($count - 1) * 0.99)] : 0.0;

    return [
        'seconds' => round($seconds, 6),
        'ops_per_sec' => round($count / max($seconds, PHP_FLOAT_EPSILON), 2),
        'rtt_avg_ms' => round($avg, 4),
        'rtt_p50_ms' => round($p50, 4),
        'rtt_p99_ms' => round($p99, 4),
        'total' => $count,
        'errors' => $errors,
    ];
}

/**
 * @return array{result: array<string, mixed>, serverOutput: string}
 */
function runSequential(string $url, int $requests, int $warmup, bool $blocking, bool $h2c = false): array
{
    $loop = new EventLoop();
    Loop::set($loop);
    $client = new HttpClient(new HttpClientOptions(h2c: $h2c), $loop);
    $result = null;

    try {
        for ($i = 0; $i < $warmup; $i++) {
            $client->sendRequest(new Request('GET', $url));
        }

        $rtts = [];
        $errors = 0;
        $start = hrtime(true);

        if ($blocking) {
            for ($i = 0; $i < $requests; $i++) {
                $t0 = hrtime(true);

                try {
                    $response = $client->sendRequest(new Request('GET', $url));

                    if ($response->getStatusCode() !== 200 || ($h2c && $response->getProtocolVersion() !== '2.0')) {
                        $errors++;
                    }
                } catch (Throwable) {
                    $errors++;
                }

                $rtts[] = (hrtime(true) - $t0) / 1e6;
            }
        } else {
            $future = async(static function () use ($client, $url, $requests, $h2c, &$rtts, &$errors): void {
                for ($i = 0; $i < $requests; $i++) {
                    $t0 = hrtime(true);

                    try {
                        $response = $client->sendRequest(new Request('GET', $url));

                        if ($response->getStatusCode() !== 200 || ($h2c && $response->getProtocolVersion() !== '2.0')) {
                            $errors++;
                        }
                    } catch (Throwable) {
                        $errors++;
                    }

                    $rtts[] = (hrtime(true) - $t0) / 1e6;
                }
            });
            awaitFuture($future, $loop);
        }

        $seconds = (hrtime(true) - $start) / 1e9;
        $result = summarize($rtts, $seconds, $errors);
    } finally {
        $client->close();
        Loop::reset();
    }

    return ['result' => $result ?? summarize([], 0.0, 1), 'serverOutput' => ''];
}

/**
 * @return array{result: array<string, mixed>, serverOutput: string}
 */
function runConcurrent(string $url, int $requests, int $concurrency, int $warmup, bool $h2c = false): array
{
    $loop = new EventLoop();
    Loop::set($loop);
    $client = new HttpClient(new HttpClientOptions(h2c: $h2c), $loop);
    $result = null;

    try {
        for ($i = 0; $i < $warmup; $i++) {
            $client->sendRequest(new Request('GET', $url));
        }

        $perWorker = intdiv($requests, $concurrency);
        $remainder = $requests % $concurrency;
        $start = hrtime(true);
        $futures = [];

        for ($i = 0; $i < $concurrency; $i++) {
            $count = $perWorker + ($i < $remainder ? 1 : 0);

            if ($count === 0) {
                continue;
            }

            $futures[] = async(static function () use ($client, $url, $count, $h2c): array {
                $rtts = [];
                $errors = 0;

                for ($j = 0; $j < $count; $j++) {
                    $t0 = hrtime(true);

                    try {
                        $response = $client->sendRequest(new Request('GET', $url));

                        if ($response->getStatusCode() !== 200 || ($h2c && $response->getProtocolVersion() !== '2.0')) {
                            $errors++;
                        }
                    } catch (Throwable) {
                        $errors++;
                    }

                    $rtts[] = (hrtime(true) - $t0) / 1e6;
                }

                return ['rtts' => $rtts, 'errors' => $errors];
            });
        }

        $chunks = awaitFuture(Future::all($futures), $loop);
        $seconds = (hrtime(true) - $start) / 1e9;
        $allRtts = [];
        $errors = 0;

        foreach ($chunks as $chunk) {
            $errors += $chunk['errors'];
            array_push($allRtts, ...$chunk['rtts']);
        }

        $result = summarize($allRtts, $seconds, $errors);
    } finally {
        $client->close();
        Loop::reset();
    }

    return ['result' => $result ?? summarize([], 0.0, 1), 'serverOutput' => ''];
}

$options = Result::parseOptions($argv);

if (isset($options['help'])) {
    echo <<<'TXT'
    Usage: php bin/run-http-client.php [options]

      --quick              small parameters (requests=5000, concurrency=20)
      --requests=20000     requests per scenario
      --concurrency=50     concurrent workers for concurrent scenario
      --warmup=100         warmup requests per scenario
      --port=9311          port for the local benchmark HTTP server
      --h2c                add HTTP/2 cleartext (prior knowledge) scenarios
      --help               show help

    TXT;
    exit(0);
}

$quick = isset($options['quick']);
$requests = Result::intOption($options, 'requests', $quick ? 5000 : 20000);
$concurrency = Result::intOption($options, 'concurrency', $quick ? 20 : 50);
$warmup = Result::intOption($options, 'warmup', $quick ? 50 : 100);
$port = Result::intOption($options, 'port', 9311);
$h2c = isset($options['h2c']);

if ($requests < 1 || $concurrency < 1 || $warmup < 0 || $port < 1 || $port > 65535) {
    fwrite(STDERR, "Invalid numeric options\n");
    exit(2);
}

$baseDir = dirname(__DIR__);
$server = startServer(['--port=' . $port, '--mode=basic'], $baseDir);
$records = [];
$warnings = [];
$startedAt = date(DATE_ATOM);

try {
    waitForServer($server);
    $url = 'http://127.0.0.1:' . $port . '/';

    $scenarios = [
        ['benchmark' => 'http_client_sequential', 'runner' => static fn (): array => runSequential($url, $requests, $warmup, false)],
        ['benchmark' => 'http_client_blocking', 'runner' => static fn (): array => runSequential($url, $requests, $warmup, true)],
        ['benchmark' => 'http_client_concurrent', 'runner' => static fn (): array => runConcurrent($url, $requests, $concurrency, $warmup)],
    ];

    if ($h2c) {
        $scenarios[] = ['benchmark' => 'http_client_h2c_sequential', 'runner' => static fn (): array => runSequential($url, $requests, $warmup, false, true)];
        $scenarios[] = ['benchmark' => 'http_client_h2c_concurrent', 'runner' => static fn (): array => runConcurrent($url, $requests, $concurrency, $warmup, true)];
    }

    foreach ($scenarios as $scenario) {
        $isConcurrent = $scenario['benchmark'] === 'http_client_concurrent'
            || $scenario['benchmark'] === 'http_client_h2c_concurrent';
        echo $scenario['benchmark'] . " (requests={$requests}, concurrency="
            . ($isConcurrent ? (string) $concurrency : '1') . ")\n";
        $outcome = $scenario['runner']();
        $result = $outcome['result'];
        $record = [
            'benchmark' => $scenario['benchmark'],
            'runtime' => 'renesans/http-client',
            'requests' => $requests,
            'concurrency' => $isConcurrent ? $concurrency : 1,
            'port' => $port,
        ] + $result;
        $records[] = $record;

        if ($result['errors'] > 0) {
            $warnings[] = $scenario['benchmark'] . ": {$result['errors']} request errors";
        }

        printf(
            "  %-24s %10.1f req/s  rtt avg=%.3f ms p50=%.3f ms p99=%.3f ms\n",
            $scenario['benchmark'],
            $result['ops_per_sec'],
            $result['rtt_avg_ms'],
            $result['rtt_p50_ms'],
            $result['rtt_p99_ms'],
        );
    }
} finally {
    stopServer($server);
}

$report = [
    'started_at' => $startedAt,
    'config' => [
        'quick' => $quick,
        'requests' => $requests,
        'concurrency' => $concurrency,
        'warmup' => $warmup,
        'h2c' => $h2c,
    ],
    'environment' => [
        'php' => PHP_VERSION,
        'opcache_jit' => ini_get('opcache.jit'),
        'opcache_jit_buffer_size' => ini_get('opcache.jit_buffer_size'),
    ],
    'records' => $records,
    'warnings' => $warnings,
];

$resultsDir = $baseDir . '/results';

if (!is_dir($resultsDir)) {
    @mkdir($resultsDir, 0777, true);
}

$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
file_put_contents($resultsDir . '/http-client-latest.json', $json);
file_put_contents($resultsDir . '/http-client-run-' . date('Ymd-His') . '.json', $json);

echo "Report saved to benchmarks/results/http-client-latest.json\n";

exit($warnings === [] ? 0 : 1);
