<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/src/HttpClientMetrics.php';
require_once dirname(__DIR__) . '/src/Stats.php';

use Psr\Http\Message\ResponseInterface;
use Renesans\Benchmarks\BenchmarkRunner;
use Renesans\Benchmarks\Environment;
use Renesans\Benchmarks\HttpClientMetrics;
use Renesans\Benchmarks\Report;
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
    $latency = HttpClientMetrics::summarize($rtts, $seconds, count($rtts) + $errors, $errors);

    return $extra + $latency;
}

function decodeBody(string $token, string $raw): ?string
{
    if ($token === '') {
        return $raw;
    }

    if ($token === 'gzip') {
        $decoded = @gzdecode($raw);

        return is_string($decoded) ? $decoded : null;
    }

    if ($token === 'zstd') {
        $decoded = @zstd_uncompress($raw);

        return is_string($decoded) ? $decoded : null;
    }

    if ($token === 'br') {
        $decoded = @brotli_uncompress($raw);

        return is_string($decoded) ? $decoded : null;
    }

    return null;
}

/**
 * @return array{bytes: int, encoding: string, errors: int}
 */
function preflightCompression(string $url, string $token, string $expectedEncoding, string $expectedBody): array
{
    $loop = new EventLoop();
    Loop::set($loop);
    $client = new HttpClient(
        new HttpClientOptions(h2c: true, decompress: false, acceptEncoding: $token),
        $loop,
    );
    $bytes = 0;
    $encoding = '';
    $errors = 0;

    try {
        $response = $client->sendRequest(new Request('GET', $url));
        $raw = (string) $response->getBody();
        $bytes = strlen($raw);
        $encoding = $response->getHeaderLine('Content-Encoding');

        if (
            $response->getStatusCode() !== 200
            || $response->getProtocolVersion() !== '2.0'
            || strcasecmp($encoding, $expectedEncoding) !== 0
        ) {
            $errors++;
        }

        $decoded = decodeBody($token, $raw);

        if ($decoded === null || $decoded !== $expectedBody) {
            $errors++;
        }
    } catch (Throwable) {
        $errors++;
    } finally {
        $client->close();
        Loop::reset();
    }

    return ['bytes' => $bytes, 'encoding' => $encoding, 'errors' => $errors];
}

function fetchIdentityBody(string $url): string
{
    $loop = new EventLoop();
    Loop::set($loop);
    $client = new HttpClient(
        new HttpClientOptions(h2c: true, decompress: false, acceptEncoding: ''),
        $loop,
    );

    try {
        $response = $client->sendRequest(new Request('GET', $url));
        $body = (string) $response->getBody();

        if (
            $response->getStatusCode() !== 200
            || $response->getProtocolVersion() !== '2.0'
            || $response->getHeaderLine('Content-Encoding') !== ''
            || $body === ''
        ) {
            throw new RuntimeException('Failed to fetch uncompressed benchmark payload');
        }

        return $body;
    } finally {
        $client->close();
        Loop::reset();
    }
}

/**
 * @param callable(ResponseInterface, string): bool $validate
 * @return array{result: array<string, mixed>}
 */
function runSequential(
    string $baseUrl,
    int $requests,
    int $warmup,
    HttpClientOptions $options,
    callable $validate,
    bool $uniqueUrl = false,
): array {
    $loop = new EventLoop();
    Loop::set($loop);
    $client = new HttpClient($options, $loop);
    static $uniqueSequence = 1;
    $result = null;

    try {
        for ($i = 0; $i < $warmup; $i++) {
            $url = $uniqueUrl ? $baseUrl . '?seq=' . $uniqueSequence++ : $baseUrl;
            $response = $client->sendRequest(new Request('GET', $url));
            (string) $response->getBody();
        }

        $start = hrtime(true);
        $future = async(static function () use (
            $client,
            $baseUrl,
            $requests,
            $uniqueUrl,
            $validate,
            &$uniqueSequence,
        ): array {
            $rtts = [];
            $errors = 0;

            for ($i = 0; $i < $requests; $i++) {
                $url = $uniqueUrl ? $baseUrl . '?seq=' . $uniqueSequence++ : $baseUrl;
                $t0 = hrtime(true);
                $success = false;

                try {
                    $response = $client->sendRequest(new Request('GET', $url));
                    $body = (string) $response->getBody();

                    if ($validate($response, $body)) {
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

        /** @var array{rtts: list<float>, errors: int} $chunk */
        $chunk = awaitFuture($future, $loop);
        $seconds = (hrtime(true) - $start) / 1e9;
        $result = summarize($chunk['rtts'], $seconds, $chunk['errors']);
    } finally {
        $client->close();
        Loop::reset();
    }

    return ['result' => $result ?? summarize([], 0.0, 1)];
}

/**
 * @return array{result: array<string, mixed>}
 */
function runCompressionScenario(
    string $url,
    string $token,
    string $expectedEncoding,
    string $expectedBody,
    int $requests,
    int $warmup,
): array {
    $preflight = preflightCompression($url, $token, $expectedEncoding, $expectedBody);
    $options = new HttpClientOptions(
        h2c: true,
        decompress: true,
        acceptEncoding: $token,
    );
    $outcome = runSequential(
        $url,
        $requests,
        $warmup,
        $options,
        static fn (ResponseInterface $response, string $body): bool => $response->getStatusCode() === 200
            && $response->getProtocolVersion() === '2.0'
            && $body === $expectedBody,
    );
    $result = $outcome['result'];
    $result['errors'] += $preflight['errors'];
    $bodyBytes = strlen($expectedBody);
    $algorithm = $token === '' ? 'identity' : $token;

    return [
        'result' => [
            'encoding' => $algorithm,
            'accept_encoding' => $token,
            'content_encoding' => $preflight['encoding'],
            'body_bytes' => $bodyBytes,
            'compressed_bytes' => $preflight['bytes'],
            'ratio' => round($preflight['bytes'] / max(1, $bodyBytes), 4),
        ] + $result,
    ];
}

/**
 * @return array{result: array<string, mixed>}
 */
function runCacheScenario(
    string $url,
    bool $miss,
    int $requests,
    int $warmup,
    int $work,
): array {
    $expectedHeader = $miss ? 'MISS' : 'HIT';
    $outcome = runSequential(
        $url,
        $requests,
        $warmup,
        new HttpClientOptions(h2c: true),
        static fn (ResponseInterface $response, string $body): bool => $response->getStatusCode() === 200
            && $response->getProtocolVersion() === '2.0'
            && $response->getHeaderLine('X-Cache') === $expectedHeader
            && $body !== '',
        $miss,
    );

    return [
        'result' => [
            'cache' => $miss ? 'miss' : 'hit',
            'expected_x_cache' => $expectedHeader,
            'unique_url' => $miss,
            'cache_work_iterations' => $work,
        ] + $outcome['result'],
    ];
}

$options = Result::parseOptions($argv);

if (isset($options['help'])) {
    echo <<<'TXT'
    Usage: php bin/run-http-features.php [options]

      --quick              quick mode (requests=400, warmup=20, cache-work=200, 3 repeats)
      --mode=quick|full    explicit mode (quick/full); --quick is legacy alias
      --requests=3000      requests per scenario per round
      --warmup=100         warmup requests per scenario
      --repeats=5          measured rounds per scenario (default: 3 quick, 5 full)
      --cache-work=200     hash iterations in the expensive cache handler
      --port=9331          port for the local compression benchmark HTTP/2 server
      --require-quiet      fail if load_average/cpu_count is above threshold
      --help               show help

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
$requests = Result::intOption($options, 'requests', $quick ? 400 : 3000);
$warmup = Result::intOption($options, 'warmup', $quick ? 20 : 100);
$repeats = Result::intOption($options, 'repeats', BenchmarkRunner::roundsForMode($mode));
$work = Result::intOption($options, 'cache-work', $quick ? 200 : 1000);
$port = Result::intOption($options, 'port', 9331);

if ($requests < 1 || $warmup < 0 || $work < 1 || $port < 1 || $port > 65534 || $repeats < 1) {
    fwrite(STDERR, "Invalid numeric options\n");
    exit(2);
}

if (Environment::requireQuiet(isset($options['require-quiet']), 'run-http-features.php')) {
    exit(2);
}

$cachePort = $port + 1;
$baseDir = dirname(__DIR__);
$records = [];
$warnings = [];
$failure = null;
$startedAt = date(DATE_ATOM);
$server = null;

try {
    $payloadUrl = 'http://127.0.0.1:' . $port . '/';
    $server = ServerProcess::start(
        $baseDir . '/bin/servers/http/renesans.php',
        ['--port=' . $port, '--mode=payload'],
        $baseDir,
    );
    $server->waitUntilReady();
    $expectedBody = fetchIdentityBody($payloadUrl);

    $compressionScenarios = [
        ['benchmark' => 'compression_identity', 'token' => '', 'encoding' => '', 'extension' => null],
        ['benchmark' => 'compression_gzip', 'token' => 'gzip', 'encoding' => 'gzip', 'extension' => null],
        ['benchmark' => 'compression_zstd', 'token' => 'zstd', 'encoding' => 'zstd', 'extension' => 'zstd'],
        ['benchmark' => 'compression_brotli', 'token' => 'br', 'encoding' => 'br', 'extension' => 'brotli'],
    ];

    foreach ($compressionScenarios as $scenario) {
        $benchmark = $scenario['benchmark'];
        $extension = $scenario['extension'];

        if ($extension !== null && !extension_loaded($extension)) {
            $warnings[] = $benchmark . ": extension {$extension} is not loaded";
            $records[] = [
                'benchmark' => $benchmark,
                'runtime' => 'renesans/http',
                'skipped' => true,
                'reason' => "extension {$extension} is not loaded",
            ];
            continue;
        }

        echo $benchmark . " (requests={$requests}, body=" . ($expectedBody === '' ? 0 : strlen($expectedBody)) . " bytes, rounds={$repeats})\n";
        $roundResults = [];
        for ($repeat = 0; $repeat < $repeats; $repeat++) {
            $outcome = runCompressionScenario(
                $payloadUrl,
                $scenario['token'],
                $scenario['encoding'],
                $expectedBody,
                $requests,
                $warmup,
            );
            $roundResults[] = $outcome['result'];
        }
        $result = HttpClientMetrics::aggregate($roundResults, $mode);
        $records[] = [
            'benchmark' => $benchmark,
            'runtime' => 'renesans/http',
            'protocol' => '2.0',
            'mode' => 'h2c',
            'measurement_mode' => $mode,
            'requests' => $requests,
            'warmup' => $warmup,
            'warmup_requests' => $warmup,
            'port' => $port,
        ] + $result;

        if ($result['errors'] > 0) {
            $warnings[] = $benchmark . ": {$result['errors']} request errors";
        }

        printf(
            "  %-22s %10.1f req/s  ratio=%.4f  rtt avg=%.3f ms p50=%.3f ms p99=%.3f ms\n",
            $benchmark,
            $result['ops_per_sec'],
            $result['ratio'],
            $result['rtt_avg_ms'],
            $result['rtt_p50_ms'],
            $result['rtt_p99_ms'],
        );
    }
} catch (Throwable $error) {
    $failure = $error;
    $warnings[] = 'compression benchmark failed: ' . $error->getMessage();
} finally {
    $server?->stop();
    $server = null;
}

if ($failure === null) {
    try {
        $cacheUrl = 'http://127.0.0.1:' . $cachePort . '/expensive';
        $server = ServerProcess::start(
            $baseDir . '/bin/servers/http/renesans.php',
            ['--port=' . $cachePort, '--mode=cache', '--work=' . $work],
            $baseDir,
        );
        $server->waitUntilReady();

        $cacheScenarios = [
            ['benchmark' => 'cache_miss', 'miss' => true],
            ['benchmark' => 'cache_hit', 'miss' => false],
        ];

        foreach ($cacheScenarios as $scenario) {
            $benchmark = $scenario['benchmark'];
            echo $benchmark . " (requests={$requests}, work={$work}, rounds={$repeats})\n";
            $roundResults = [];
            for ($repeat = 0; $repeat < $repeats; $repeat++) {
                $outcome = runCacheScenario($cacheUrl, $scenario['miss'], $requests, $warmup, $work);
                $roundResults[] = $outcome['result'];
            }
            $result = HttpClientMetrics::aggregate($roundResults, $mode);
            $records[] = [
                'benchmark' => $benchmark,
                'runtime' => 'renesans/http',
                'protocol' => '2.0',
                'mode' => 'h2c',
                'measurement_mode' => $mode,
                'requests' => $requests,
                'warmup' => $warmup,
                'warmup_requests' => $warmup,
                'port' => $cachePort,
            ] + $result;

            if ($result['errors'] > 0) {
                $warnings[] = $benchmark . ": {$result['errors']} request errors";
            }

            printf(
                "  %-22s %10.1f req/s  rtt avg=%.3f ms p50=%.3f ms p99=%.3f ms\n",
                $benchmark,
                $result['ops_per_sec'],
                $result['rtt_avg_ms'],
                $result['rtt_p50_ms'],
                $result['rtt_p99_ms'],
            );
        }
    } catch (Throwable $error) {
        $failure = $error;
        $warnings[] = 'cache benchmark failed: ' . $error->getMessage();
    } finally {
        $server?->stop();
    }
}

$report = [
    'started_at' => $startedAt,
    'config' => [
        'requests' => $requests,
        'warmup' => $warmup,
        'repeats' => $repeats,
        'cache_work' => $work,
        'port' => $port,
        'cache_port' => $cachePort,
        'protocol' => '2.0',
    ],
    'environment' => [
        'zstd' => extension_loaded('zstd'),
        'brotli' => extension_loaded('brotli'),
    ] + Environment::capture(),
    'methodology' => [
        'compression' => 'HTTP/2 h2c sequential requests to a real HttpServer returning a ~64 KiB JSON body; server ResponseCompressor negotiates gzip/zstd/br by Accept-Encoding, client decompresses. Preflight fetch with decompress=false verifies Content-Encoding, decodes the body and records compressed_bytes/ratio. compression_identity uses an empty Accept-Encoding.',
        'cache' => 'HTTP/2 h2c sequential requests to HttpServer with ResponseCacheMiddleware and a deterministic CPU-expensive handler (sha256 chain of cache_work iterations). cache_miss uses a unique query string for every request so every request is X-Cache: MISS and runs the handler; cache_hit reuses one URL after warmup so every measured response is X-Cache: HIT and skips the handler.',
    ],
    'records' => $records,
    'warnings' => $warnings,
];

$report = Report::finalize($report, $startedAt, $startTime, $quick, $mode, $loadStart);
$resultsDir = $baseDir . '/results';

try {
    $runFile = Report::save($resultsDir, 'http-features-latest.json', 'http-features', $report);
} catch (Throwable $e) {
    fwrite(STDERR, "cannot write report: {$e->getMessage()}\n");
    exit(1);
}

if (!empty($report['environment']['noisy'])) {
    echo 'WARN  noisy host: ' . ($report['environment']['noisy_reason'] ?? 'load_average/cpu_count above threshold') . "\n";
}

echo "Report saved to benchmarks/results/http-features-latest.json ({$runFile})\n";

if ($failure !== null) {
    fwrite(STDERR, 'HTTP features benchmark failed: ' . $failure->getMessage() . PHP_EOL);
}

exit($failure !== null || $warnings !== [] ? 1 : 0);
