<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/vendor/autoload.php';

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Benchmarks\Result;
use Renesans\Benchmarks\ServerProcess;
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

/**
 * @param list<float> $rtts
 * @param array<string, mixed> $extra
 * @return array<string, mixed>
 */
function summarize(array $rtts, float $seconds, int $errors, array $extra = []): array
{
    sort($rtts, SORT_NUMERIC);
    $count = count($rtts);
    $avg = $count > 0 ? array_sum($rtts) / $count : 0.0;
    $p50 = $count > 0 ? $rtts[(int) floor(($count - 1) * 0.50)] : 0.0;
    $p99 = $count > 0 ? $rtts[(int) floor(($count - 1) * 0.99)] : 0.0;

    return $extra + [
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
 * @return array{result: array<string, mixed>}
 */
function runSequential(
    string $url,
    int $requests,
    int $warmup,
    string $expectedBody,
    bool $push = false,
): array {
    $loop = new EventLoop();
    Loop::set($loop);
    $client = new HttpClient(new HttpClientOptions(h2c: true, http2Push: $push), $loop);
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

        $start = hrtime(true);
        $future = async(static function () use ($client, $url, $requests, $expectedBody): array {
            $rtts = [];
            $errors = 0;

            for ($i = 0; $i < $requests; $i++) {
                $t0 = hrtime(true);

                try {
                    $response = $client->sendRequest(new Request('GET', $url));
                    $body = (string) $response->getBody();

                    if (
                        $response->getStatusCode() !== 200
                        || $response->getProtocolVersion() !== '2.0'
                        || $body !== $expectedBody
                    ) {
                        $errors++;
                    }
                } catch (Throwable) {
                    $errors++;
                }

                $rtts[] = (hrtime(true) - $t0) / 1e6;
            }

            return ['rtts' => $rtts, 'errors' => $errors];
        });

        /** @var array{rtts: list<float>, errors: int} $chunk */
        $chunk = awaitFuture($future, $loop);
        $seconds = (hrtime(true) - $start) / 1e9;
        $errors = $chunk['errors'];
        $extra = [];

        if ($push) {
            $expectedPushes = $requests + $warmup;
            $deadline = hrtime(true) + 5_000_000_000;

            while ($pushState['total'] < $expectedPushes && hrtime(true) < $deadline) {
                $loop->runOnce(Duration::fromMilliseconds(5));
            }

            $missing = max(0, $expectedPushes - $pushState['total']);
            $errors += $pushState['errors'] + $missing;
            $extra = [
                'pushed_responses' => $pushState['total'],
                'expected_pushes' => $expectedPushes,
            ];
        }

        $result = summarize($chunk['rtts'], $seconds, $errors, $extra);
    } finally {
        $client->close();
        Loop::reset();
    }

    return ['result' => $result ?? summarize([], 0.0, 1)];
}

/**
 * @return array{result: array<string, mixed>}
 */
function runConcurrent(
    string $url,
    int $requests,
    int $concurrency,
    int $warmup,
    string $expectedBody,
    bool $captureStreams = false,
): array {
    $loop = new EventLoop();
    Loop::set($loop);
    $client = new HttpClient(new HttpClientOptions(h2c: true), $loop);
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

            $futures[] = async(static function () use (
                $client,
                $url,
                $count,
                $expectedBody,
                $captureStreams,
            ): array {
                $rtts = [];
                $errors = 0;
                $maxStreams = 0;

                for ($j = 0; $j < $count; $j++) {
                    $t0 = hrtime(true);

                    try {
                        $response = $client->sendRequest(new Request('GET', $url));
                        $body = (string) $response->getBody();

                        if (
                            $response->getStatusCode() !== 200
                            || $response->getProtocolVersion() !== '2.0'
                            || $body !== $expectedBody
                        ) {
                            $errors++;
                        }

                        if ($captureStreams) {
                            $observed = $response->getHeaderLine('X-Streams-At-Start');

                            if ($observed === '' || !ctype_digit($observed)) {
                                $errors++;
                            } elseif ((int) $observed > $maxStreams) {
                                $maxStreams = (int) $observed;
                            }
                        }
                    } catch (Throwable) {
                        $errors++;
                    }

                    $rtts[] = (hrtime(true) - $t0) / 1e6;
                }

                return ['rtts' => $rtts, 'errors' => $errors, 'max_streams' => $maxStreams];
            });
        }

        /** @var list<array{rtts: list<float>, errors: int, max_streams: int}> $chunks */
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

      --quick              small parameters (requests=500, concurrency=10, warmup=20)
      --requests=5000      requests per scenario
      --concurrency=50     concurrent HTTP/2 streams for concurrent/multiplex scenarios
      --warmup=100         warmup requests per scenario
      --port=9321          port for the local benchmark HTTP/2 server
      --help               show help

    TXT;
    exit(0);
}

$quick = isset($options['quick']);
$requests = Result::intOption($options, 'requests', $quick ? 500 : 5000);
$concurrency = Result::intOption($options, 'concurrency', $quick ? 10 : 50);
$warmup = Result::intOption($options, 'warmup', $quick ? 20 : 100);
$port = Result::intOption($options, 'port', 9321);

if ($requests < 1 || $concurrency < 1 || $warmup < 0 || $port < 1 || $port > 65535) {
    fwrite(STDERR, "Invalid numeric options\n");
    exit(2);
}

$baseDir = dirname(__DIR__);
$records = [];
$warnings = [];
$failure = null;
$startedAt = date(DATE_ATOM);
$server = null;

try {
    $server = ServerProcess::start(
        $baseDir . '/bin/servers/http/renesans.php',
        ['--port=' . $port, '--mode=push'],
        $baseDir,
    );
    $server->waitUntilReady();
    $url = 'http://127.0.0.1:' . $port;

    $scenarios = [
        [
            'benchmark' => 'http2_sequential',
            'runtime' => 'renesans/http2',
            'concurrency' => 1,
            'runner' => static fn (): array => runSequential($url . '/', $requests, $warmup, 'OK'),
        ],
        [
            'benchmark' => 'http2_concurrent',
            'runtime' => 'renesans/http2',
            'concurrency' => $concurrency,
            'runner' => static fn (): array => runConcurrent($url . '/', $requests, $concurrency, $warmup, 'OK'),
        ],
        [
            'benchmark' => 'http2_multiplex',
            'runtime' => 'renesans/http2',
            'concurrency' => $concurrency,
            'runner' => static fn (): array => runConcurrent(
                $url . '/multiplex',
                $requests,
                $concurrency,
                $warmup,
                'ok',
                true,
            ),
        ],
        [
            'benchmark' => 'http2_push',
            'runtime' => 'renesans/http2',
            'concurrency' => 1,
            'runner' => static fn (): array => runSequential($url . '/index', $requests, $warmup, 'index', true),
        ],
    ];

    foreach ($scenarios as $scenario) {
        $benchmark = $scenario['benchmark'];
        echo $benchmark . " (requests={$requests}, concurrency={$scenario['concurrency']})\n";
        $outcome = $scenario['runner']();
        $result = $outcome['result'];
        $record = [
            'benchmark' => $benchmark,
            'runtime' => $scenario['runtime'],
            'protocol' => '2.0',
            'mode' => 'h2c',
            'requests' => $requests,
            'concurrency' => $scenario['concurrency'],
            'warmup' => $warmup,
            'port' => $port,
        ] + $result;
        $records[] = $record;

        if ($result['errors'] > 0) {
            $warnings[] = $benchmark . ": {$result['errors']} request errors";
        }

        if (
            $benchmark === 'http2_multiplex'
            && isset($result['max_streams_at_start'])
            && (int) $result['max_streams_at_start'] < min(2, $concurrency)
        ) {
            $warnings[] = $benchmark . ': concurrent HTTP/2 streams were not observed';
        }

        printf(
            "  %-20s %10.1f req/s  rtt avg=%.3f ms p50=%.3f ms p99=%.3f ms\n",
            $benchmark,
            $result['ops_per_sec'],
            $result['rtt_avg_ms'],
            $result['rtt_p50_ms'],
            $result['rtt_p99_ms'],
        );
    }
} catch (Throwable $error) {
    $failure = $error;
    $warnings[] = 'benchmark failed: ' . $error->getMessage();
} finally {
    $server?->stop();
}

$report = [
    'started_at' => $startedAt,
    'config' => [
        'quick' => $quick,
        'requests' => $requests,
        'concurrency' => $concurrency,
        'warmup' => $warmup,
        'port' => $port,
        'protocol' => '2.0',
        'mode' => 'h2c',
    ],
    'environment' => [
        'php' => PHP_VERSION,
        'opcache_jit' => ini_get('opcache.jit'),
        'opcache_jit_buffer_size' => ini_get('opcache.jit_buffer_size'),
        'zstd' => extension_loaded('zstd'),
        'brotli' => extension_loaded('brotli'),
    ],
    'records' => $records,
    'warnings' => $warnings,
];

$resultsDir = $baseDir . '/results';

if (!is_dir($resultsDir)) {
    @mkdir($resultsDir, 0777, true);
}

$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
file_put_contents($resultsDir . '/http2-latest.json', $json);
file_put_contents($resultsDir . '/http2-run-' . date('Ymd-His') . '.json', $json);

echo "Report saved to benchmarks/results/http2-latest.json\n";

if ($failure !== null) {
    fwrite(STDERR, 'HTTP/2 benchmark failed: ' . $failure->getMessage() . PHP_EOL);
}

exit($failure !== null || $warnings !== [] ? 1 : 0);
