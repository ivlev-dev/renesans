<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/vendor/autoload.php';

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Benchmarks\BenchmarkRunner;
use Renesans\Benchmarks\Environment;
use Renesans\Benchmarks\Report;
use Renesans\Benchmarks\Result;
use Renesans\Benchmarks\ServerProcess;
use Renesans\Benchmarks\TlsFixture;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;
use Time\Duration;

use function Renesans\Coroutine\async;

function awaitFuture(Future $future, EventLoop $loop): mixed
{
    while (!$future->isSettled()) {
        $loop->runOnce(Duration::fromMilliseconds(10));
    }

    return $future->await();
}

function summarize(array $rtts, float $seconds, int $errors, array $extra = []): array
{
    sort($rtts, SORT_NUMERIC);
    $count = count($rtts);
    $avg = $count > 0 ? array_sum($rtts) / $count : 0.0;
    $p50 = $count > 0 ? $rtts[(int) floor(($count - 1) * 0.50)] : 0.0;
    $p99 = $count > 0 ? $rtts[(int) floor(($count - 1) * 0.99)] : 0.0;

    return $extra + [
        'seconds' => round(max($seconds, PHP_FLOAT_EPSILON), 6),
        'ops_per_sec' => round($count / max($seconds, PHP_FLOAT_EPSILON), 2),
        'rtt_avg_ms' => round($avg, 4),
        'rtt_p50_ms' => round($p50, 4),
        'rtt_p99_ms' => round($p99, 4),
        'total' => $count,
        'attempts' => $count + $errors,
        'successful' => $count,
        'errors' => $errors,
    ];
}

/**
 * @param list<array<string, mixed>> $records
 * @return array<string, mixed>
 */
function aggregateRounds(array $records, string $mode): array
{
    if ($records === []) {
        return summarize([], 0.0, 1);
    }

    $ops = array_map(static fn (array $record): float => (float) ($record['ops_per_sec'] ?? 0.0), $records);
    $summary = \Renesans\Benchmarks\Stats::summary($ops);
    $medianRecord = $records[(int) floor((count($records) - 1) * 0.5)];
    $streamsPerRound = array_map(
        static fn (array $record): int => (int) ($record['max_streams_at_start'] ?? 0),
        $records,
    );
    usort($records, static fn (array $a, array $b): int => ((float) ($a['ops_per_sec'] ?? 0.0)) <=> ((float) ($b['ops_per_sec'] ?? 0.0)));
    $base = $records[(int) floor((count($records) - 1) * 0.5)];

    $fields = [
        'seconds' => round(array_sum(array_map(static fn (array $record): float => (float) ($record['seconds'] ?? 0.0), $records)), 6),
        'ops_per_sec' => round($summary['median'], 2),
        'rtt_avg_ms' => round(\Renesans\Benchmarks\Stats::median(array_map(static fn (array $record): float => (float) ($record['rtt_avg_ms'] ?? 0.0), $records)), 4),
        'rtt_p50_ms' => round(\Renesans\Benchmarks\Stats::median(array_map(static fn (array $record): float => (float) ($record['rtt_p50_ms'] ?? 0.0), $records)), 4),
        'rtt_p99_ms' => round(\Renesans\Benchmarks\Stats::median(array_map(static fn (array $record): float => (float) ($record['rtt_p99_ms'] ?? 0.0), $records)), 4),
        'total' => array_sum(array_map(static fn (array $record): int => (int) ($record['total'] ?? 0), $records)),
        'attempts' => array_sum(array_map(static fn (array $record): int => (int) ($record['attempts'] ?? $record['total'] ?? 0), $records)),
        'successful' => array_sum(array_map(static fn (array $record): int => (int) ($record['successful'] ?? $record['total'] ?? 0), $records)),
        'errors' => array_sum(array_map(static fn (array $record): int => (int) ($record['errors'] ?? 0), $records)),
        'rounds' => count($records),
        'repeats' => count($records),
        'stdev_percent' => round($summary['stdev_percent'], 3),
        'min_ops_per_sec' => round($summary['min'], 2),
        'max_ops_per_sec' => round($summary['max'], 2),
        'round_ops_per_sec' => array_map(static fn (float $value): float => round($value, 2), $ops),
        'mode' => $mode,
        'quick' => $mode === 'quick',
    ] + $base;

    if (array_key_exists('max_streams_at_start', $base)) {
        $fields['round_max_streams_at_start'] = $streamsPerRound;
        $fields['min_round_max_streams_at_start'] = min($streamsPerRound);
    }

    return $fields;
}

function runSequential(
    string $url,
    int $requests,
    int $warmup,
    string $expectedBody,
    HttpClientOptions $options,
    bool $push = false,
): array {
    $loop = new EventLoop();
    Loop::set($loop);
    $client = new HttpClient($options, $loop);
    $pushState = ['total' => 0, 'errors' => 0];
    $result = null;

    if ($push) {
        $client->setPushHandler(
            static function (RequestInterface $request, ResponseInterface $response) use (&$pushState): void {
                $pushState['total']++;

                if (
                    $request->getUri()->getPath() !== '/asset'
                    || $request->getProtocolVersion() !== '2.0'
                    || $response->getStatusCode() !== 200
                    || $response->getProtocolVersion() !== '2.0'
                    || (string) $response->getBody() !== 'asset'
                ) {
                    $pushState['errors']++;
                }
            },
        );
    }

    try {
        for ($i = 0; $i < $warmup; $i++) {
            $response = $client->sendRequest(new Request('GET', $url));
            (string) $response->getBody();
        }

        $pushBaseline = $pushState['total'];
        $start = hrtime(true);
        $future = async(static function () use ($client, $url, $requests, $expectedBody, $options): array {
            $rtts = [];
            $errors = 0;

            for ($i = 0; $i < $requests; $i++) {
                $t0 = hrtime(true);
                $success = false;

                try {
                    $response = $client->sendRequest(new Request('GET', $url));
                    $body = (string) $response->getBody();
                    $protocol = $options->h2c || $options->http2 ? '2.0' : '1.1';

                    if (
                        $response->getStatusCode() === 200
                        && $response->getProtocolVersion() === $protocol
                        && $body === $expectedBody
                    ) {
                        $success = true;
                    } else {
                        $errors++;
                    }
                } catch (Throwable) {
                    $errors++;
                }

                if ($success) {
                    $rtts[] = (hrtime(true) - $t0) / 1e6;
                }
            }

            return ['rtts' => $rtts, 'errors' => $errors];
        });

        $chunk = awaitFuture($future, $loop);
        $extra = [];
        $pushWaitSeconds = 0.0;

        if ($push) {
            $pushStarted = hrtime(true);
            $deadline = hrtime(true) + 10_000_000_000;

            while ($pushState['total'] < $pushBaseline + $requests && hrtime(true) < $deadline) {
                $loop->runOnce(Duration::fromMilliseconds(1));
            }

            $pushWaitSeconds = (hrtime(true) - $pushStarted) / 1e9;
            $missing = max(0, ($pushBaseline + $requests) - $pushState['total']);
            $chunk['errors'] += $pushState['errors'] + $missing;
            $extra = [
                'pushed_responses' => $pushState['total'],
                'expected_pushes' => $pushBaseline + $requests,
                'push_wait_seconds' => round($pushWaitSeconds, 6),
                'push_timing_included' => true,
            ];
        }

        $seconds = (hrtime(true) - $start) / 1e9;
        $result = summarize($chunk['rtts'], $seconds, $chunk['errors'], $extra);
    } finally {
        $client->close();
        Loop::reset();
    }

    return ['result' => $result ?? summarize([], 0.0, 1)];
}

function runConcurrent(
    string $url,
    int $requests,
    int $concurrency,
    int $warmup,
    string $expectedBody,
    HttpClientOptions $options,
    bool $captureStreams = false,
): array {
    $loop = new EventLoop();
    Loop::set($loop);
    $client = new HttpClient($options, $loop);
    $result = null;

    try {
        for ($i = 0; $i < $warmup; $i++) {
            $response = $client->sendRequest(new Request('GET', $url));
            (string) $response->getBody();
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

            $futures[] = async(static function () use ($client, $url, $count, $expectedBody, $captureStreams): array {
                $rtts = [];
                $errors = 0;
                $maxStreams = 0;

                for ($j = 0; $j < $count; $j++) {
                    $t0 = hrtime(true);
                    $success = false;

                    try {
                        $response = $client->sendRequest(new Request('GET', $url));
                        $body = (string) $response->getBody();
                        $valid = $response->getStatusCode() === 200
                            && $response->getProtocolVersion() === '2.0'
                            && $body === $expectedBody;

                        if ($captureStreams) {
                            $observed = $response->getHeaderLine('X-Streams-At-Start');

                            if ($observed === '' || !ctype_digit($observed)) {
                                $valid = false;
                            } elseif ((int) $observed > $maxStreams) {
                                $maxStreams = (int) $observed;
                            }
                        }

                        if ($valid) {
                            $success = true;
                        } else {
                            $errors++;
                        }
                    } catch (Throwable) {
                        $errors++;
                    }

                    if ($success) {
                        $rtts[] = (hrtime(true) - $t0) / 1e6;
                    }
                }

                return ['rtts' => $rtts, 'errors' => $errors, 'max_streams' => $maxStreams];
            });
        }

        $chunks = awaitFuture(Future::all($futures), $loop);
        $seconds = (hrtime(true) - $start) / 1e9;
        $allRtts = [];
        $errors = 0;
        $maxStreams = 0;

        foreach ($chunks as $chunk) {
            $errors += $chunk['errors'];
            $maxStreams = max($maxStreams, $chunk['max_streams']);
            array_push($allRtts, ...$chunk['rtts']);
        }

        $extra = $captureStreams ? ['max_streams_at_start' => $maxStreams] : [];
        $result = summarize($allRtts, $seconds, $errors, $extra);
    } finally {
        $client->close();
        Loop::reset();
    }

    return ['result' => $result ?? summarize([], 0.0, 1)];
}

$options = Result::parseOptions($argv);

if (isset($options['help'])) {
    echo <<<'TXT'
    Usage: php bin/run-http2.php [options]

      --quick              quick mode: smaller parameters, 3 repeats instead of 5
      --mode=quick|full    explicit mode (quick/full); --quick is legacy alias
      --requests=5000      requests per scenario per round (quick: 2000)
      --concurrency=50     concurrent HTTP/2 streams for concurrent/multiplex scenarios
      --warmup=100         warmup requests per scenario
      --repeats=5          measured rounds per scenario (default: 3 quick, 5 full)
      --tls                add HTTP/2 over TLS (ALPN h2) scenarios
      --port=9321          port for the local benchmark HTTP/2 server
      --require-quiet      fail if load_average/cpu_count is above threshold
      --help               show help

    TXT;
    exit(0);
}

$startTime = microtime(true);
$startedAt = date(DATE_ATOM);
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
$requests = Result::intOption($options, 'requests', $quick ? 2000 : 5000);
$concurrency = Result::intOption($options, 'concurrency', $quick ? 10 : 50);
$warmup = Result::intOption($options, 'warmup', $quick ? 20 : 100);
$repeats = Result::intOption($options, 'repeats', BenchmarkRunner::roundsForMode($mode));
$port = Result::intOption($options, 'port', 9321);
$tls = isset($options['tls']) || isset($options['https']);

if ($requests < 1 || $concurrency < 1 || $warmup < 0 || $port < 1 || $port > 65535 || $repeats < 1) {
    fwrite(STDERR, "Invalid numeric options\n");
    exit(2);
}

if (Environment::requireQuiet(isset($options['require-quiet']), 'run-http2.php')) {
    exit(2);
}

$baseDir = dirname(__DIR__);
$records = [];
$warnings = [];
$failure = null;
$server = null;
$tlsServer = null;
$tlsFixture = null;
$tlsPort = $port + 1;

try {
    if ($tls) {
        $tlsFixture = TlsFixture::generate();
    }

    $server = ServerProcess::start($baseDir . '/bin/servers/http/renesans.php', ['--port=' . $port, '--mode=push'], $baseDir);
    $server->waitUntilReady();
    if ($tls && $tlsFixture !== null) {
        $tlsServer = ServerProcess::start($baseDir . '/bin/servers/http/renesans.php', [
            '--port=' . $tlsPort,
            '--mode=push',
            '--tls-cert=' . $tlsFixture['cert'],
            '--tls-key=' . $tlsFixture['key'],
        ], $baseDir);
        $tlsServer->waitUntilReady();
    }
    $httpUrl = 'http://127.0.0.1:' . $port;
    $httpsUrl = 'https://127.0.0.1:' . $tlsPort;
    $h2cOptions = new HttpClientOptions(h2c: true);
    $h2TlsOptions = new HttpClientOptions(http2: true, h2c: false, allowSelfSigned: true, caFile: $tlsFixture !== null ? $tlsFixture['cert'] : null);

    $scenarios = [
        ['benchmark' => 'http2_sequential', 'transport' => 'h2c', 'concurrency' => 1, 'runner' => static fn (): array => runSequential($httpUrl . '/', $requests, $warmup, 'OK', $h2cOptions)],
        ['benchmark' => 'http2_concurrent', 'transport' => 'h2c', 'concurrency' => $concurrency, 'runner' => static fn (): array => runConcurrent($httpUrl . '/', $requests, $concurrency, $warmup, 'OK', $h2cOptions)],
        ['benchmark' => 'http2_multiplex', 'transport' => 'h2c', 'concurrency' => $concurrency, 'runner' => static fn (): array => runConcurrent($httpUrl . '/multiplex', $requests, $concurrency, $warmup, 'ok', $h2cOptions, true)],
        ['benchmark' => 'http2_push', 'transport' => 'h2c', 'concurrency' => 1, 'runner' => static fn (): array => runSequential($httpUrl . '/index', $requests, $warmup, 'index', new HttpClientOptions(h2c: true, http2Push: true), true)],
    ];

    if ($tls) {
        $scenarios[] = ['benchmark' => 'http2_tls_sequential', 'transport' => 'tls', 'concurrency' => 1, 'runner' => static fn (): array => runSequential($httpsUrl . '/', $requests, $warmup, 'OK', $h2TlsOptions)];
        $scenarios[] = ['benchmark' => 'http2_tls_concurrent', 'transport' => 'tls', 'concurrency' => $concurrency, 'runner' => static fn (): array => runConcurrent($httpsUrl . '/', $requests, $concurrency, $warmup, 'OK', $h2TlsOptions)];
        $scenarios[] = ['benchmark' => 'http2_multiplex_tls', 'transport' => 'tls', 'concurrency' => $concurrency, 'runner' => static fn (): array => runConcurrent($httpsUrl . '/multiplex', $requests, $concurrency, $warmup, 'ok', $h2TlsOptions, true)];
    }

    foreach ($scenarios as $scenario) {
        $benchmark = $scenario['benchmark'];
        echo $benchmark . " (requests={$requests}, concurrency={$scenario['concurrency']}, rounds={$repeats})\n";
        $roundResults = [];

        for ($repeat = 0; $repeat < $repeats; $repeat++) {
            $outcome = $scenario['runner']();
            $roundResults[] = $outcome['result'];
        }

        $result = aggregateRounds($roundResults, $mode);
        $record = [
            'benchmark' => $benchmark,
            'runtime' => $scenario['transport'] === 'tls' ? 'renesans/http2-tls' : 'renesans/http2',
            'protocol' => '2.0',
            'mode' => $scenario['transport'],
            'transport' => $scenario['transport'],
            'requests' => $requests,
            'concurrency' => $scenario['concurrency'],
            'warmup' => $warmup,
            'port' => $scenario['transport'] === 'tls' ? $tlsPort : $port,
        ] + $result;
        $records[] = $record;

        if ($result['errors'] > 0) {
            $warnings[] = $benchmark . ": {$result['errors']} request errors";
        }

        if (
            str_starts_with($benchmark, 'http2_multiplex')
            && isset($result['min_round_max_streams_at_start'])
            && (int) $result['min_round_max_streams_at_start'] < max(2, (int) ceil($scenario['concurrency'] * 0.5))
        ) {
            $warnings[] = $benchmark . ': concurrent HTTP/2 streams were not observed at half of requested concurrency in every round';
        }

        printf(
            "  %-28s %10.1f req/s  rtt avg=%.3f ms p50=%.3f ms p99=%.3f ms errors=%d stdev=%.1f%%\n",
            $benchmark,
            $result['ops_per_sec'],
            $result['rtt_avg_ms'],
            $result['rtt_p50_ms'],
            $result['rtt_p99_ms'],
            $result['errors'],
            $result['stdev_percent'],
        );
    }
} catch (Throwable $error) {
    $failure = $error;
    $warnings[] = 'benchmark failed: ' . $error->getMessage();
} finally {
    $server?->stop();
    $tlsServer?->stop();
    if ($tlsFixture !== null) {
        TlsFixture::cleanup($tlsFixture);
    }
}

$report = [
    'started_at' => $startedAt,
    'config' => [
        'requests' => $requests,
        'concurrency' => $concurrency,
        'warmup' => $warmup,
        'repeats' => $repeats,
        'port' => $port,
        'tls_port' => $tls ? $tlsPort : null,
        'protocol' => '2.0',
        'h2c' => true,
        'tls' => $tls,
    ],
    'environment' => [
        'zstd' => extension_loaded('zstd'),
        'brotli' => extension_loaded('brotli'),
        'openssl' => extension_loaded('openssl'),
    ] + Environment::capture(),
    'records' => $records,
    'warnings' => $warnings,
];

$report = Report::finalize($report, $startedAt, $startTime, $quick, $mode, $loadStart);
$resultsDir = $baseDir . '/results';

try {
    $runFile = Report::save($resultsDir, 'http2-latest.json', 'http2', $report);
} catch (Throwable $e) {
    fwrite(STDERR, "cannot write report: {$e->getMessage()}\n");
    exit(1);
}

if (!empty($report['environment']['noisy'])) {
    echo 'WARN  noisy host: ' . ($report['environment']['noisy_reason'] ?? 'load_average/cpu_count above threshold') . "\n";
}

echo "Report saved to benchmarks/results/http2-latest.json ({$runFile})\n";

if ($failure !== null) {
    fwrite(STDERR, 'HTTP/2 benchmark failed: ' . $failure->getMessage() . PHP_EOL);
}

exit($failure !== null || $warnings !== [] ? 1 : 0);
