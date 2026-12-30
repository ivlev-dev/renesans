<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/src/Stats.php';

use Renesans\Benchmarks\BenchmarkRunner;
use Renesans\Benchmarks\Environment;
use Renesans\Benchmarks\PhpCommand;
use Renesans\Benchmarks\Report;
use Renesans\Benchmarks\Result;
use Renesans\Benchmarks\Stats;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3Request;
use Renesans\Quic\QuicClient;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicServer;
use Renesans\WebSocket\Hub\HubOptions;
use Renesans\WebSocket\Hub\WebSocketHub;
use Time\Duration;

/**
 * @return array{0: OpenSSLAsymmetricKey, 1: string}
 */
function extendedCertificate(): array
{
    $key = @openssl_pkey_new([
        'private_key_type' => OPENSSL_KEYTYPE_EC,
        'curve_name' => 'prime256v1',
    ]);

    if ($key === false) {
        throw new RuntimeException('Failed to create QUIC benchmark key');
    }

    $csr = @openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);

    if ($csr === false) {
        throw new RuntimeException('Failed to create QUIC benchmark CSR');
    }

    $certificate = @openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256'], 12345);

    if ($certificate === false) {
        throw new RuntimeException('Failed to sign QUIC benchmark certificate');
    }

    $pem = '';

    if (!openssl_x509_export($certificate, $pem)) {
        throw new RuntimeException('Failed to export QUIC benchmark certificate');
    }

    return [$key, $pem];
}

function pumpUntil(EventLoop $loop, callable $condition, float $timeout, ?QuicClient $client = null): void
{
    $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);

    while (!$condition()) {
        if (hrtime(true) >= $deadline) {
            throw new RuntimeException('Extended benchmark condition timed out');
        }

        $client?->flush();
        $loop->runOnce(Duration::fromMilliseconds(1));
    }
}

/**
 * @return array<string, mixed>
 */
function quicUdpHandshake(bool $quick, int $rounds): array
{
    [$key, $pem] = extendedCertificate();
    $iterations = $quick ? 4 : 10;
    $roundOps = [];
    $roundSeconds = [];
    $latencies = [];
    $totalOps = 0;
    $totalSeconds = 0.0;

    for ($round = 0; $round < $rounds; $round++) {
        $loop = new EventLoop();
        Loop::set($loop);
        $server = new QuicServer('127.0.0.1:0', $pem, $key, requireRetry: false);
        $serverConnections = 0;
        $server->onConnection(static function (QuicConnection $connection) use (&$serverConnections): void {
            $serverConnections++;
        });
        $server->start();
        $roundStarted = hrtime(true);

        try {
            for ($i = 0; $i < $iterations; $i++) {
                $client = new QuicClient();
                $expected = $serverConnections + 1;
                $opStarted = hrtime(true);
                $connection = $client->connect($server->getAddress(), insecure: true);
                pumpUntil($loop, static function () use ($connection, &$serverConnections, $expected): bool {
                    return $connection->isConnected() && $serverConnections >= $expected;
                }, 2.0, $client);
                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;
                $client->stop();
            }
        } finally {
            $server->stop();
            Loop::reset();
        }

        $seconds = max(PHP_FLOAT_EPSILON, (hrtime(true) - $roundStarted) / 1_000_000_000);
        $roundSeconds[] = $seconds;
        $roundOps[] = $iterations / $seconds;
        $totalOps += $iterations;
        $totalSeconds += $seconds;
    }

    $summary = Stats::summary($roundOps);
    $latency = BenchmarkRunner::latencySummary($latencies);
    $mode = $quick ? 'quick' : 'full';

    return [
        'benchmark' => 'quic_udp_handshake',
        'runtime' => 'renesans/quic-udp',
        'package' => 'quic',
        'ops' => $totalOps,
        'seconds' => round($totalSeconds, 6),
        'ops_per_sec' => round($summary['median'], 2),
        'rtt_avg_ms' => $latency['rtt_avg_ms'],
        'rtt_p50_ms' => $latency['rtt_p50_ms'],
        'rtt_p99_ms' => $latency['rtt_p99_ms'],
        'rounds' => $rounds,
        'repeats' => $rounds,
        'stdev_percent' => round($summary['stdev_percent'], 3),
        'min_ops_per_sec' => round($summary['min'], 2),
        'max_ops_per_sec' => round($summary['max'], 2),
        'round_ops_per_sec' => array_map(static fn (float $value): float => round($value, 2), $roundOps),
        'warmup_iterations' => 0,
        'warmup_seconds' => 0.0,
        'memory_peak_bytes' => memory_get_peak_usage(true),
        'mode' => $mode,
        'quick' => $quick,
        'errors' => 0,
        'transport' => 'udp-loopback',
        'notes' => 'real UDP loopback QUIC handshake with self-signed certificate',
    ];
}

/**
 * @return array<string, mixed>
 */
function quicUdpHttp3(bool $quick, int $rounds): array
{
    [$key, $pem] = extendedCertificate();
    $iterations = $quick ? 20 : 80;
    $roundOps = [];
    $latencies = [];
    $totalOps = 0;
    $totalSeconds = 0.0;

    for ($round = 0; $round < $rounds; $round++) {
        $loop = new EventLoop();
        Loop::set($loop);
        $server = new QuicServer('127.0.0.1:0', $pem, $key, requireRetry: false);
        $serverH3 = null;
        $server->onConnection(static function (QuicConnection $connection) use (&$serverH3): void {
            $http3 = new Http3Connection($connection, true);
            $serverH3 = $http3;
            $http3->onRequest(static function (Http3Request $request) use ($http3): void {
                $http3->respond($request->streamId, 200, ['content-type' => 'text/plain'], 'ok');
            });
        });
        $server->start();
        $client = new QuicClient();
        $roundStarted = hrtime(true);

        try {
            $connection = $client->connect($server->getAddress(), insecure: true);
            $clientH3 = new Http3Connection($connection, false);
            pumpUntil($loop, static function () use ($clientH3, &$serverH3): bool {
                return $clientH3->isReady() && $serverH3 !== null && $serverH3->isReady();
            }, 2.0, $client);

            for ($i = 0; $i < $iterations; $i++) {
                $responses = [];
                $opStarted = hrtime(true);
                $clientH3->request('GET', '/bench', onResponse: static function ($response) use (&$responses): void {
                    $responses[] = $response->status;
                });
                $client->flush();
                pumpUntil($loop, static function () use (&$responses): bool {
                    return count($responses) > 0;
                }, 2.0, $client);

                if ($responses[0] !== 200) {
                    throw new RuntimeException('Unexpected HTTP/3 response status: ' . (string) $responses[0]);
                }

                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;
            }
        } finally {
            $client->stop();
            $server->stop();
            Loop::reset();
        }

        $seconds = max(PHP_FLOAT_EPSILON, (hrtime(true) - $roundStarted) / 1_000_000_000);
        $roundOps[] = $iterations / $seconds;
        $totalOps += $iterations;
        $totalSeconds += $seconds;
    }

    $summary = Stats::summary($roundOps);
    $latency = BenchmarkRunner::latencySummary($latencies);
    $mode = $quick ? 'quick' : 'full';

    return [
        'benchmark' => 'quic_udp_http3_request',
        'runtime' => 'renesans/quic-udp',
        'package' => 'quic',
        'ops' => $totalOps,
        'seconds' => round($totalSeconds, 6),
        'ops_per_sec' => round($summary['median'], 2),
        'rtt_avg_ms' => $latency['rtt_avg_ms'],
        'rtt_p50_ms' => $latency['rtt_p50_ms'],
        'rtt_p99_ms' => $latency['rtt_p99_ms'],
        'rounds' => $rounds,
        'repeats' => $rounds,
        'stdev_percent' => round($summary['stdev_percent'], 3),
        'min_ops_per_sec' => round($summary['min'], 2),
        'max_ops_per_sec' => round($summary['max'], 2),
        'round_ops_per_sec' => array_map(static fn (float $value): float => round($value, 2), $roundOps),
        'warmup_iterations' => 0,
        'warmup_seconds' => 0.0,
        'memory_peak_bytes' => memory_get_peak_usage(true),
        'mode' => $mode,
        'quick' => $quick,
        'errors' => 0,
        'transport' => 'udp-loopback',
        'notes' => 'real HTTP/3 request/response over UDP loopback QUIC server; p50/p99 over requests',
    ];
}

/**
 * @return array<string, mixed>
 */
function websocketHubBroadcast(bool $quick): array
{
    require_once dirname(__DIR__, 2) . '/packages/websocket/tests/Support/ScriptedTransport.php';
    require_once dirname(__DIR__, 2) . '/packages/websocket/tests/Support/HubConnectionFixture.php';
    $connections = $quick ? 50 : 100;
    $mode = $quick ? 'quick' : 'full';
    $payload = str_repeat('b', 128);

    $setup = static function () use ($connections): array {
        $hub = new WebSocketHub(new Renesans\WebSocket\Hub\RoomManager(new HubOptions(allowAnonymous: true)));
        $room = 'broadcast-bench';
        for ($i = 0; $i < $connections; $i++) {
            $fixture = new Renesans\WebSocket\Tests\Support\HubConnectionFixture();
            $hub->join($fixture->connection, $room);
        }
        return [$hub, $room];
    };

    [$hub, $room] = $setup();
    $measured = BenchmarkRunner::measure(static function () use ($hub, $room, $payload, $connections): void {
        $delivered = $hub->broadcastRaw($room, $payload);
        if ($delivered !== $connections) {
            throw new RuntimeException('Unexpected broadcast fan-out: ' . $delivered);
        }
    }, [
        'mode' => $mode,
        'budget' => $quick ? 0.12 : 0.4,
        'warmup' => 20,
        'ops_per_iteration' => $connections,
        'capture_latency' => true,
        'chunk' => 1,
        'max_chunk' => 32,
    ]);

    return [
        'benchmark' => 'ws_hub_broadcast',
        'runtime' => 'renesans/websocket-hub',
        'package' => 'websocket',
        'notes' => 'WebSocketHub::broadcastRaw to ' . $connections . ' in-memory connections, ops=delivered messages',
        'connections' => $connections,
        'errors' => 0,
    ] + $measured;
}

/**
 * @return array<string, mixed>
 */
function httpStreamingBackpressure(bool $quick, int $rounds): array
{
    $baseDir = dirname(__DIR__);
    $port = 9361;
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open(PhpCommand::script($baseDir . '/bin/servers/http/stream-server.php', ['--port=' . $port]), $descriptors, $pipes, $baseDir);

    if (!is_resource($process)) {
        throw new RuntimeException('Failed to start stream server');
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    $ready = '';
    $deadline = microtime(true) + 10.0;

    while (!str_contains($ready, "READY\n") && microtime(true) < $deadline) {
        $ready .= (string) stream_get_contents($pipes[1]);
        if (!str_contains($ready, "READY\n")) {
            usleep(20_000);
        }
    }

    if (!str_contains($ready, "READY\n")) {
        proc_terminate($process, SIGKILL);
        proc_close($process);
        throw new RuntimeException('Stream server did not become ready');
    }

    $roundOps = [];
    $latencies = [];
    $totalBytes = 0;
    $totalSeconds = 0.0;
    $totalChunks = 0;

    try {
        for ($round = 0; $round < $rounds; $round++) {
            $client = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 5);

            if ($client === false) {
                throw new RuntimeException("Failed to connect to stream server: {$errstr}");
            }

            stream_set_timeout($client, 5);
            $request = "GET /stream HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n";
            fwrite($client, $request);
            $started = hrtime(true);
            $head = '';

            while (!str_contains($head, "\r\n\r\n")) {
                $chunk = fread($client, 8192);
                if ($chunk === false || $chunk === '') {
                    throw new RuntimeException('Stream server closed before headers');
                }
                $head .= $chunk;
            }

            [$headerPart, $body] = explode("\r\n\r\n", $head, 2);
            if (!str_contains(strtolower($headerPart), 'transfer-encoding: chunked')) {
                throw new RuntimeException('Expected chunked streaming response');
            }

            $readLine = static function ($socket, string $initial): array {
                $buffer = $initial;
                while (($pos = strpos($buffer, "\r\n")) === false) {
                    $more = fread($socket, 4096);
                    if ($more === false || $more === '') {
                        throw new RuntimeException('Streaming response truncated');
                    }
                    $buffer .= $more;
                }

                return [substr($buffer, 0, $pos), substr($buffer, $pos + 2)];
            };
            $readExact = static function ($socket, int $length, string $initial): array {
                $buffer = $initial;
                while (strlen($buffer) < $length) {
                    $more = fread($socket, max(4096, $length - strlen($buffer)));
                    if ($more === false || $more === '') {
                        throw new RuntimeException('Streaming chunk truncated');
                    }
                    $buffer .= $more;
                }

                return [substr($buffer, 0, $length), substr($buffer, $length)];
            };

            $buffer = $body;
            $roundBytes = 0;
            $roundChunks = 0;

            while (true) {
                $chunkStarted = hrtime(true);
                [$sizeLine, $buffer] = $readLine($client, $buffer);
                $size = hexdec(trim(explode(';', $sizeLine)[0]));

                if ($size === 0) {
                    break;
                }

                [, $buffer] = $readExact($client, $size + 2, $buffer);
                $latencies[] = (hrtime(true) - $chunkStarted) / 1_000_000;
                $roundBytes += $size;
                $roundChunks++;
            }

            fclose($client);
            $seconds = max(PHP_FLOAT_EPSILON, (hrtime(true) - $started) / 1_000_000_000);
            $roundOps[] = $roundBytes / $seconds;
            $totalBytes += $roundBytes;
            $totalChunks += $roundChunks;
            $totalSeconds += $seconds;
        }
    } finally {
        proc_terminate($process, SIGTERM);
        usleep(100_000);
        if (proc_get_status($process)['running']) {
            proc_terminate($process, SIGKILL);
        }
        @fclose($pipes[1]);
        @fclose($pipes[2]);
        proc_close($process);
    }

    $summary = Stats::summary($roundOps);
    $latency = BenchmarkRunner::latencySummary($latencies);
    $mode = $quick ? 'quick' : 'full';

    return [
        'benchmark' => 'http_streaming_chunked',
        'runtime' => 'renesans/raw-stream',
        'package' => 'http',
        'ops' => $totalBytes,
        'seconds' => round($totalSeconds, 6),
        'ops_per_sec' => round($summary['median'], 2),
        'bytes_per_sec' => round($summary['median'], 2),
        'total_bytes' => $totalBytes,
        'total_chunks' => $totalChunks,
        'rtt_avg_ms' => $latency['rtt_avg_ms'],
        'rtt_p50_ms' => $latency['rtt_p50_ms'],
        'rtt_p99_ms' => $latency['rtt_p99_ms'],
        'rounds' => $rounds,
        'repeats' => $rounds,
        'stdev_percent' => round($summary['stdev_percent'], 3),
        'min_ops_per_sec' => round($summary['min'], 2),
        'max_ops_per_sec' => round($summary['max'], 2),
        'round_ops_per_sec' => array_map(static fn (float $value): float => round($value, 2), $roundOps),
        'warmup_iterations' => 0,
        'warmup_seconds' => 0.0,
        'memory_peak_bytes' => memory_get_peak_usage(true),
        'mode' => $mode,
        'quick' => $quick,
        'errors' => 0,
        'transport' => 'tcp-loopback-chunked',
        'notes' => 'chunked HTTP streaming with partial-write/backpressure handling, ops=bytes/sec',
    ];
}

$options = Result::parseOptions($argv);

if (isset($options['help'])) {
    echo <<<'TXT'
    Usage: php bin/run-extended.php [options]

      --quick               quick mode: 3 repeats instead of 5
      --mode=quick|full     explicit mode (quick/full)
      --repeats=5           measured rounds (default: 3 quick, 5 full)
      --require-quiet       fail if load_average/cpu_count is above threshold
      --self-test           run helper self-test
      --help                show help

    Extended scenarios: real UDP-loopback QUIC handshake/HTTP3 request, WebSocketHub broadcast
    fan-out, chunked HTTP streaming/backpressure. Report: benchmarks/results/extended-latest.json.
    TXT;
    exit(0);
}

if (isset($options['self-test'])) {
    $values = Stats::summary([100.0, 90.0, 110.0]);
    if (abs($values['median'] - 100.0) > 1e-9 || $values['stdev_percent'] <= 0.0) {
        fwrite(STDERR, "extended stats self-test failed\n");
        exit(1);
    }
    echo "extended self-test OK\n";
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
$rounds = Result::intOption($options, 'repeats', BenchmarkRunner::roundsForMode($mode));

if (Environment::requireQuiet(isset($options['require-quiet']), 'run-extended.php')) {
    exit(2);
}

$records = [];
$warnings = [];

foreach ([
    'quic_udp_handshake' => static fn (): array => quicUdpHandshake($quick, $rounds),
    'quic_udp_http3_request' => static fn (): array => quicUdpHttp3($quick, $rounds),
    'ws_hub_broadcast' => static fn (): array => websocketHubBroadcast($quick),
    'http_streaming_chunked' => static fn (): array => httpStreamingBackpressure($quick, $rounds),
] as $name => $runner) {
    echo $name . " (rounds={$rounds})\n";

    try {
        $record = $runner();
        $records[] = $record;
        printf(
            "  %-28s %12.1f ops/s  p50=%.4f ms p99=%.4f ms stdev=%.1f%%\n",
            $name,
            (float) $record['ops_per_sec'],
            (float) ($record['rtt_p50_ms'] ?? 0.0),
            (float) ($record['rtt_p99_ms'] ?? 0.0),
            (float) ($record['stdev_percent'] ?? 0.0),
        );
    } catch (Throwable $error) {
        $records[] = ['benchmark' => $name, 'runtime' => 'renesans', 'skipped' => true, 'reason' => $error->getMessage()];
        $warnings[] = $name . ': ' . $error->getMessage();
    }
}

$report = [
    'started_at' => $startedAt,
    'config' => ['repeats' => $rounds],
    'environment' => Environment::capture(),
    'records' => $records,
    'warnings' => $warnings,
];

$report = Report::finalize($report, $startedAt, $startTime, $quick, $mode, $loadStart);
$baseDir = dirname(__DIR__);
$resultsDir = $baseDir . '/results';

try {
    $runFile = Report::save($resultsDir, 'extended-latest.json', 'extended', $report);
} catch (Throwable $e) {
    fwrite(STDERR, "cannot write report: {$e->getMessage()}\n");
    exit(1);
}

if (!empty($report['environment']['noisy'])) {
    echo 'WARN  noisy host: ' . ($report['environment']['noisy_reason'] ?? 'load_average/cpu_count above threshold') . "\n";
}

echo "Report saved to benchmarks/results/extended-latest.json ({$runFile})\n";

exit($warnings === [] ? 0 : 1);
