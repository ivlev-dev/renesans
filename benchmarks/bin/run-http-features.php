<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/vendor/autoload.php';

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
    $sequence = 1;
    $result = null;

    try {
        for ($i = 0; $i < $warmup; $i++) {
            $url = $uniqueUrl ? $baseUrl . '?seq=' . $sequence++ : $baseUrl;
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
            &$sequence,
        ): array {
            $rtts = [];
            $errors = 0;

            for ($i = 0; $i < $requests; $i++) {
                $url = $uniqueUrl ? $baseUrl . '?seq=' . $sequence++ : $baseUrl;
                $t0 = hrtime(true);

                try {
                    $response = $client->sendRequest(new Request('GET', $url));
                    $body = (string) $response->getBody();

                    if (!$validate($response, $body)) {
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

      --quick              small parameters (requests=400, warmup=20, cache-work=200)
      --requests=3000      requests per scenario
      --warmup=100         warmup requests per scenario
      --cache-work=200     hash iterations in the expensive cache handler
      --port=9331          port for the local compression benchmark HTTP/2 server
      --help               show help

    TXT;
    exit(0);
}

$quick = isset($options['quick']);
$requests = Result::intOption($options, 'requests', $quick ? 400 : 3000);
$warmup = Result::intOption($options, 'warmup', $quick ? 20 : 100);
$work = Result::intOption($options, 'cache-work', $quick ? 200 : 1000);
$port = Result::intOption($options, 'port', 9331);

if ($requests < 1 || $warmup < 0 || $work < 1 || $port < 1 || $port > 65534) {
    fwrite(STDERR, "Invalid numeric options\n");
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

        echo $benchmark . " (requests={$requests}, body=" . ($expectedBody === '' ? 0 : strlen($expectedBody)) . " bytes)\n";
        $outcome = runCompressionScenario(
            $payloadUrl,
            $scenario['token'],
            $scenario['encoding'],
            $expectedBody,
            $requests,
            $warmup,
        );
        $result = $outcome['result'];
        $records[] = [
            'benchmark' => $benchmark,
            'runtime' => 'renesans/http',
            'protocol' => '2.0',
            'mode' => 'h2c',
            'requests' => $requests,
            'warmup' => $warmup,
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
            echo $benchmark . " (requests={$requests}, work={$work})\n";
            $outcome = runCacheScenario($cacheUrl, $scenario['miss'], $requests, $warmup, $work);
            $result = $outcome['result'];
            $records[] = [
                'benchmark' => $benchmark,
                'runtime' => 'renesans/http',
                'protocol' => '2.0',
                'mode' => 'h2c',
                'requests' => $requests,
                'warmup' => $warmup,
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
        'quick' => $quick,
        'requests' => $requests,
        'warmup' => $warmup,
        'cache_work' => $work,
        'port' => $port,
        'cache_port' => $cachePort,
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
    'methodology' => [
        'compression' => 'HTTP/2 h2c sequential requests to a real HttpServer returning a ~64 KiB JSON body; server ResponseCompressor negotiates gzip/zstd/br by Accept-Encoding, client decompresses. Preflight fetch with decompress=false verifies Content-Encoding, decodes the body and records compressed_bytes/ratio. compression_identity uses an empty Accept-Encoding.',
        'cache' => 'HTTP/2 h2c sequential requests to HttpServer with ResponseCacheMiddleware and a deterministic CPU-expensive handler (sha256 chain of cache_work iterations). cache_miss uses a unique query string for every request so every request is X-Cache: MISS and runs the handler; cache_hit reuses one URL after warmup so every measured response is X-Cache: HIT and skips the handler.',
    ],
    'records' => $records,
    'warnings' => $warnings,
];

$resultsDir = $baseDir . '/results';

if (!is_dir($resultsDir)) {
    @mkdir($resultsDir, 0777, true);
}

$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
file_put_contents($resultsDir . '/http-features-latest.json', $json);
file_put_contents($resultsDir . '/http-features-run-' . date('Ymd-His') . '.json', $json);

echo "Report saved to benchmarks/results/http-features-latest.json\n";

if ($failure !== null) {
    fwrite(STDERR, 'HTTP features benchmark failed: ' . $failure->getMessage() . PHP_EOL);
}

exit($failure !== null || $warnings !== [] ? 1 : 0);
