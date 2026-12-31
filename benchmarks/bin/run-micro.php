#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Микробенчмарки горячих путей пакетов.
 *
 * Использование:
 *   php benchmarks/bin/run-micro.php --list
 *   php benchmarks/bin/run-micro.php <case> [--rounds=5]
 *   php benchmarks/bin/run-micro.php all
 *   php benchmarks/bin/run-micro.php --self-test
 *
 * Каждый запуск печатает JSON-строки с CPU-временем (getrusage), wall-временем
 * (hrtime) и пиковой памятью. Для A/B-сравнения запускайте скрипт из baseline-
 * и candidate-checkout чередующимися отдельными процессами (N=7) и сравнивайте
 * медиану/минимум ns_per_op (пример методики — benchmarks/README.md).
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require dirname(__DIR__) . '/vendor/autoload.php';
$benchmarkAutoload = dirname(__DIR__) . '/vendor/autoload.php';

if (is_file($benchmarkAutoload)) {
    require_once $benchmarkAutoload;
}

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Cache\Store\FileStore;
use Renesans\Cache\Store\RedisStore;
use Renesans\Http\Cors\CorsMiddleware;
use Renesans\Http\Cors\CorsOptions;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Router;
use Renesans\Http2\Hpack\HpackHuffman;
use Renesans\Observability\Dev\InMemoryProfileStore;
use Renesans\Observability\Dev\RequestProfile;
use Renesans\Observability\Metrics\Histogram;
use Renesans\Orm\Collection\ArrayCollection;
use Renesans\Orm\Collection\PersistentCollection;
use Renesans\Quic\Congestion\CongestionController;
use Renesans\Quic\Congestion\Pacer;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleCodec;
use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3Setting;
use Renesans\Quic\Http3\Http3Request;
use Renesans\Quic\Http3\QPackDecoder;
use Renesans\Quic\Http3\QPackEncoder;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\WebTransport\WebTransportCapsule;
use Renesans\Quic\WebTransport\WebTransportSession;
use Renesans\Quic\WebTransport\WebTransportStream;
use Renesans\Quic\Crypto\InitialSecrets;
use Renesans\Quic\Crypto\PacketCipher;
use Renesans\Quic\Frame\StreamFrame;
use Renesans\Quic\FrameCodec;
use Renesans\Quic\Packet\InitialPacket;
use Renesans\Quic\PacketCodec;
use Renesans\Quic\Tls\CertificateEntry;
use Renesans\Quic\Tls\CertificateMessage;
use Renesans\Quic\Tls\CertificateSigner;
use Renesans\Quic\Tls\CertificateValidator;
use Renesans\Quic\Tls\CertificateVerifier;
use Renesans\Quic\Tls\CertificateVerify;
use Renesans\Quic\Tls\ClientHello;
use Renesans\Quic\Tls\HandshakeMessage;
use Renesans\Quic\Tls\HandshakeType;
use Renesans\Quic\Tls\KeyUpdate;
use Renesans\Quic\Tls\ServerTicketStore;
use Renesans\Quic\Tls\Tls13Client;
use Renesans\Quic\Tls\Tls13Extensions;
use Renesans\Quic\Tls\Tls13Server;
use Renesans\Quic\Tls\Tls13KeySchedule;
use Renesans\Quic\Tls\X25519;
use Renesans\Quic\Transport\TransportParameters;
use Renesans\Quic\VarInt;
use Renesans\Quic\Tls\X509;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Scheduler\CronExpression;
use Renesans\Security\ContentSecurityPolicy;
use Renesans\Security\Internal\IpAddress;
use Renesans\Security\TrustedProxies;
use Renesans\Testing\PhpUnit\FakeHttpClient;

final class MicroBenchItem
{
    public function __construct(public readonly int $id)
    {
    }
}

function cpuSeconds(): float
{
    $r = getrusage();

    return $r['ru_utime.tv_sec'] + $r['ru_utime.tv_usec'] / 1_000_000
        + $r['ru_stime.tv_sec'] + $r['ru_stime.tv_usec'] / 1_000_000;
}

/**
 * Медиана: для нечётного N — центральный элемент, для чётного N — среднее двух центральных.
 *
 * @param list<int|float> $values
 */
function median(array $values): float
{
    return \Renesans\Benchmarks\Stats::median($values);
}

/**
 * @param callable(): void $fn
 * @param array<string, mixed> $extra
 */
function stats(string $case, callable $fn, int $iterations, int $rounds = 5, array $extra = []): void
{
    $warmupStarted = hrtime(true);
    $fn();
    $warmupSeconds = (hrtime(true) - $warmupStarted) / 1_000_000_000;

    if (function_exists('memory_reset_peak_usage')) {
        memory_reset_peak_usage();
    }
    $memoryBaseline = memory_get_usage();

    $times = [];
    $opsPerSecRounds = [];
    $totalCpuNs = 0;
    $totalWallNs = 0;

    for ($r = 0; $r < $rounds; $r++) {
        $startWall = hrtime(true);
        $startCpu = cpuSeconds();

        for ($i = 0; $i < $iterations; $i++) {
            $fn();
        }

        $cpu = cpuSeconds() - $startCpu;
        $wall = hrtime(true) - $startWall;
        $cpuNs = $cpu * 1_000_000_000;
        $times[] = ['cpu_ns' => $cpuNs, 'wall_ns' => $wall];
        $totalCpuNs += $cpuNs;
        $totalWallNs += $wall;
        $opsPerSecRounds[] = $cpu > 0.0 ? $iterations / $cpu : 0.0;
    }

    $medianCpu = median(array_column($times, 'cpu_ns'));
    $medianWall = median(array_column($times, 'wall_ns'));
    $nsPerOp = $medianCpu / max(1, $iterations);
    $summary = \Renesans\Benchmarks\Stats::summary($opsPerSecRounds);
    $memoryPeak = memory_get_peak_usage();
    $mode = (string) ($GLOBALS['benchMode'] ?? 'full');

    echo json_encode([
        'case' => $case,
        'iterations' => $iterations,
        'rounds' => $rounds,
        'repeats' => $rounds,
        'cpu_ms' => round($medianCpu / 1_000_000, 3),
        'ns_per_op' => round($nsPerOp, 1),
        'ops_per_sec' => round($summary['median'], 0),
        'min_ops_per_sec' => round($summary['min'], 0),
        'max_ops_per_sec' => round($summary['max'], 0),
        'stdev_percent' => round($summary['stdev_percent'], 3),
        'round_ops_per_sec' => array_map(static fn (float $value): float => round($value, 0), $opsPerSecRounds),
        'wall_ms' => round($medianWall / 1_000_000, 3),
        'total_cpu_ms' => round($totalCpuNs / 1_000_000, 3),
        'total_wall_ms' => round($totalWallNs / 1_000_000, 3),
        'peak_mb' => round($memoryPeak / 1048576, 2),
        'baseline_mb' => round($memoryBaseline / 1048576, 2),
        'peak_delta_mb' => round(max(0, $memoryPeak - $memoryBaseline) / 1048576, 2),
        'peak_delta_bytes' => max(0, $memoryPeak - $memoryBaseline),
        'warmup_iterations' => 1,
        'warmup_seconds' => round($warmupSeconds, 6),
        'mode' => $mode,
        'quick' => $mode === 'quick',
    ] + $extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
}

/**
 * @param list<string> $initial
 */
function pumpQuicConnections(QuicConnection $client, QuicConnection $server, array $initial = []): void
{
    $toServer = [...$initial, ...$client->flush()];
    $toClient = $server->flush();

    for ($round = 0; $round < 200; $round++) {
        $nextToServer = [];
        $nextToClient = [];

        foreach ($toServer as $datagram) {
            $nextToClient = [...$nextToClient, ...$server->receiveDatagram($datagram)];
        }

        foreach ($toClient as $datagram) {
            $nextToServer = [...$nextToServer, ...$client->receiveDatagram($datagram)];
        }

        $nextToServer = [...$nextToServer, ...$client->flush()];
        $nextToClient = [...$nextToClient, ...$server->flush()];

        if ($nextToServer === [] && $nextToClient === []) {
            return;
        }

        $toServer = $nextToServer;
        $toClient = $nextToClient;
    }

    throw new RuntimeException('QUIC benchmark pump did not converge');
}

function benchTlsHandshake(Tls13Client $client, Tls13Server $server): void
{
    $initial = $client->start();
    $serverOutputs = $server->receive($initial->encode());
    $clientOutputs = [];

    foreach ($serverOutputs as $output) {
        $clientOutputs = [...$clientOutputs, ...$client->receive($output->encode())];
    }

    foreach ($clientOutputs as $output) {
        $server->receive($output->encode());
    }

    if (!$client->isComplete() || !$server->isComplete()) {
        throw new RuntimeException('TLS benchmark handshake did not complete');
    }
}

/**
 * @return array{0: string, 1: string}
 */
function benchCertificateChain(): array
{
    $directory = \sys_get_temp_dir() . '/renesans-quic-bench-' . \bin2hex(\random_bytes(4));

    if (!\mkdir($directory, 0700, true)) {
        throw new RuntimeException('Failed to create benchmark certificate directory');
    }

    $rootConfig = $directory . '/root.cnf';
    $leafConfig = $directory . '/leaf.cnf';

    try {
        if (\file_put_contents($rootConfig, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nbasicConstraints=CA:TRUE\nkeyUsage=keyCertSign,cRLSign\n") === false) {
            throw new RuntimeException('Failed to write root certificate config');
        }

        if (\file_put_contents($leafConfig, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nsubjectAltName=DNS:localhost\nbasicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=serverAuth\n") === false) {
            throw new RuntimeException('Failed to write leaf certificate config');
        }

        $rootKey = @\openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

        if ($rootKey === false) {
            throw new RuntimeException('Failed to create benchmark root key');
        }

        $rootCsr = @\openssl_csr_new(['commonName' => 'Bench CA'], $rootKey, ['digest_alg' => 'sha256']);
        $rootCertificate = $rootCsr === false ? false : @\openssl_csr_sign(
            $rootCsr,
            null,
            $rootKey,
            365,
            ['digest_alg' => 'sha256', 'config' => $rootConfig, 'x509_extensions' => 'ext'],
            1,
        );

        if ($rootCertificate === false) {
            throw new RuntimeException('Failed to create benchmark root certificate');
        }

        $rootPem = '';

        if (!\openssl_x509_export($rootCertificate, $rootPem)) {
            throw new RuntimeException('Failed to export benchmark root certificate');
        }

        $leafKey = @\openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

        if ($leafKey === false) {
            throw new RuntimeException('Failed to create benchmark leaf key');
        }

        $leafCsr = @\openssl_csr_new(['commonName' => 'localhost'], $leafKey, ['digest_alg' => 'sha256']);
        $leafCertificate = $leafCsr === false ? false : @\openssl_csr_sign(
            $leafCsr,
            $rootCertificate,
            $rootKey,
            30,
            ['digest_alg' => 'sha256', 'config' => $leafConfig, 'x509_extensions' => 'ext'],
            2,
        );

        if ($leafCertificate === false) {
            throw new RuntimeException('Failed to create benchmark leaf certificate');
        }

        $leafPem = '';

        if (!\openssl_x509_export($leafCertificate, $leafPem)) {
            throw new RuntimeException('Failed to export benchmark leaf certificate');
        }

        return [$rootPem, $leafPem];
    } finally {
        @\unlink($rootConfig);
        @\unlink($leafConfig);
        @\rmdir($directory);
    }
}

/**
 * @return array{0: QuicConnection, 1: QuicConnection, 2: WebTransportSession, 3: WebTransportSession}
 */
function benchSetupWebTransport(string $pem, OpenSSLAsymmetricKey $ecKey, TransportParameters $serverParameters): array
{
    $clientConnection = \Renesans\Benchmarks\QuicBench::client(insecure: true);
    $serverConnection = QuicConnection::server($pem, $ecKey, $serverParameters);
    $wtSettings = [
        Http3Setting::ENABLE_CONNECT_PROTOCOL => 1,
        Http3Setting::H3_DATAGRAM => 1,
        Http3Setting::WT_ENABLED => 1,
        Http3Setting::WT_INITIAL_MAX_DATA => 1_048_576,
        Http3Setting::WT_INITIAL_MAX_STREAMS_UNI => 1000,
        Http3Setting::WT_INITIAL_MAX_STREAMS_BIDI => 1000,
    ];
    $server3 = new Http3Connection($serverConnection, true, $wtSettings);
    $client3 = new Http3Connection($clientConnection, false, $wtSettings);
    $serverSession = null;
    $server3->onRequest(static function (Http3Request $request) use ($server3, &$serverSession): void {
        if ($request->protocol !== 'webtransport-h3') {
            $server3->respond($request->streamId, 405);

            return;
        }

        $serverSession = $server3->acceptWebTransport($request);
    });
    pumpQuicConnections($clientConnection, $serverConnection, $clientConnection->start());
    $session = $client3->openWebTransportSession('localhost', '/wt');
    pumpQuicConnections($clientConnection, $serverConnection);

    if (!$session->isEstablished() || !$serverSession instanceof WebTransportSession) {
        throw new RuntimeException('WebTransport benchmark session setup failed');
    }

    return [$clientConnection, $serverConnection, $session, $serverSession];
}

$cases = [
    'router' => static function (int $rounds): void {
        $response = new Response(201, ['Content-Type' => 'application/json'], '{"ok":true}');
        $handler = new class ($response) implements RequestHandlerInterface {
            public function __construct(private readonly ResponseInterface $response)
            {
            }
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };
        $middleware = new class () implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $handler->handle($request);
            }
        };
        $router = new Router();
        for ($i = 0; $i < 200; $i++) {
            $router->get('/static/' . $i, $handler);
        }
        for ($i = 0; $i < 100; $i++) {
            $router->addRoute('GET', '/api/items/{id:\d+}/' . $i, $handler, [$middleware, $middleware, $middleware]);
        }
        $request = new ServerRequest('GET', 'http://localhost/api/items/123/50');
        stats('router:dynamic+3mw', static function () use ($router, $request): void {
            $router->handle($request);
        }, 30000, $rounds);
    },
    'cors' => static function (int $rounds): void {
        $origins = [];
        for ($i = 0; $i < 80; $i++) {
            $origins[] = 'https://app' . $i . '.example.com';
        }
        for ($i = 0; $i < 20; $i++) {
            $origins[] = 'https://*.preview' . $i . '.example.com';
        }
        $options = new CorsOptions(
            allowedOrigins: $origins,
            allowedMethods: ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
            allowedHeaders: ['Content-Type', 'Authorization', 'X-Request-Id', 'X-Custom-1', 'X-Custom-2', 'X-Custom-3', 'X-Custom-4', 'X-Custom-5'],
            exposedHeaders: ['X-Request-Id', 'X-Custom-1', 'Retry-After'],
            allowCredentials: true,
            maxAge: 600,
        );
        $middleware = new CorsMiddleware($options);
        $response = new Response(200, ['Content-Type' => 'application/json'], '{}');
        $handler = new class ($response) implements RequestHandlerInterface {
            public function __construct(private readonly ResponseInterface $response)
            {
            }
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };
        $actual = new ServerRequest('GET', 'http://localhost/resource', [
            'Origin' => 'https://app79.example.com',
            'Accept' => 'application/json',
        ]);
        $preflight = new ServerRequest('OPTIONS', 'http://localhost/resource', [
            'Origin' => 'https://app79.example.com',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'content-type, authorization, x-custom-5',
        ]);
        stats('cors:actual', static function () use ($middleware, $actual, $handler): void {
            $middleware->process($actual, $handler);
        }, 40000, $rounds);
        stats('cors:preflight', static function () use ($middleware, $preflight, $handler): void {
            $middleware->process($preflight, $handler);
        }, 40000, $rounds);
    },
    'hpack' => static function (int $rounds): void {
        $payload = str_repeat('abcdefghijklmnopqrstuvwxyz0123456789', 16);
        $encoded = HpackHuffman::encode($payload);
        $before = memory_get_usage();
        $decoded = HpackHuffman::decode($encoded);
        $after = memory_get_usage();
        if ($decoded !== $payload) {
            throw new RuntimeException('Huffman roundtrip failed');
        }
        stats('hpack:decode', static function () use ($encoded): void {
            HpackHuffman::decode($encoded);
        }, 20000, $rounds, [
            'encoded_bytes' => strlen($encoded),
            'memory_after_init_mb' => round(memory_get_usage() / 1048576, 2),
            'static_table_delta_kb' => round(($after - $before) / 1024, 1),
        ]);
    },
    'filestore' => static function (int $rounds): void {
        $dir = sys_get_temp_dir() . '/renesans-bench-fs-' . bin2hex(random_bytes(4));
        $store = new FileStore($dir);
        $path = Closure::bind(function (string $key): string {
            return $this->path($key);
        }, $store, FileStore::class);
        $i = 0;
        stats('filestore:path_cache_eviction', static function () use ($path, &$i): void {
            $path('key-' . $i++);
        }, 20000, $rounds);
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    },
    'redisstore' => static function (int $rounds): void {
        $client = new RedisClient(new RedisOptions(host: '127.0.0.1', port: 6379));
        $store = new RedisStore($client, 'renesans:bench:');
        $redisKey = Closure::bind(function (string $key): string {
            return $this->redisKey($key);
        }, $store, RedisStore::class);
        $glob = Closure::bind(function (): string {
            return $this->globPattern();
        }, $store, RedisStore::class);
        $i = 0;
        stats('redisstore:key_cache_eviction', static function () use ($redisKey, &$i): void {
            $redisKey('key-' . $i++);
        }, 20000, $rounds);
        stats('redisstore:glob_pattern', static function () use ($glob): void {
            $glob();
        }, 50000, $rounds);
    },
    'fakehttp' => static function (int $rounds): void {
        $request = new Request('GET', 'http://fake.local/test');
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $memoryBaseline = memory_get_usage();
        $times = [];
        $roundOps = [];
        for ($r = 0; $r < $rounds; $r++) {
            $client = new FakeHttpClient();
            for ($i = 0; $i < 5000; $i++) {
                $client->queue(new Response(200, ['Content-Type' => 'text/plain'], 'ok'));
            }
            $start = cpuSeconds();
            for ($i = 0; $i < 5000; $i++) {
                $client->sendRequest($request);
            }
            $duration = cpuSeconds() - $start;
            $times[] = $duration;
            $roundOps[] = $duration > 0.0 ? 5000 / $duration : 0.0;
        }
        $median = median($times) * 1_000_000_000;
        $summary = \Renesans\Benchmarks\Stats::summary($roundOps);
        $memoryPeak = memory_get_peak_usage();
        $mode = (string) ($GLOBALS['benchMode'] ?? 'full');
        echo json_encode([
            'case' => 'fakehttp:queue_5000',
            'iterations' => 5000,
            'rounds' => $rounds,
            'repeats' => $rounds,
            'cpu_ms' => round($median / 1_000_000, 3),
            'ns_per_op' => round($median / 5000, 1),
            'ops_per_sec' => round($summary['median'], 0),
            'min_ops_per_sec' => round($summary['min'], 0),
            'max_ops_per_sec' => round($summary['max'], 0),
            'stdev_percent' => round($summary['stdev_percent'], 3),
            'peak_mb' => round($memoryPeak / 1048576, 2),
            'baseline_mb' => round($memoryBaseline / 1048576, 2),
            'peak_delta_mb' => round(max(0, $memoryPeak - $memoryBaseline) / 1048576, 2),
            'warmup_iterations' => 0,
            'warmup_seconds' => 0.0,
            'mode' => $mode,
            'quick' => $mode === 'quick',
        ]), "\n";
    },
    'ip' => static function (int $rounds): void {
        $accesses = [];
        for ($p = 0; $p < 6; $p++) {
            $phase = [];
            for ($i = 0; $i < 512; $i++) {
                $n = $p * 512 + $i;
                $phase[] = '10.' . (($n >> 16) & 0xFF) . '.' . (($n >> 8) & 0xFF) . '.' . ($n & 0xFF);
            }
            for ($r = 0; $r < 12; $r++) {
                foreach ($phase as $ip) {
                    $accesses[] = $ip;
                }
            }
        }
        $counter = 0;
        $total = count($accesses);
        stats('ip:cache_eviction_phases', static function () use ($accesses, $total, &$counter): void {
            $idx = $counter % $total;
            $counter++;
            IpAddress::normalize($accesses[$idx]);
        }, $total, $rounds);
    },
    'trusted' => static function (int $rounds): void {
        $proxies = new TrustedProxies(['10.0.0.0/8', '192.168.0.0/16', '172.16.0.0/12', '203.0.113.0/24']);
        $accesses = [];
        for ($p = 0; $p < 6; $p++) {
            $phase = [];
            for ($i = 0; $i < 512; $i++) {
                $n = $p * 512 + $i;
                $phase[] = '198.' . (($n >> 16) & 0xFF) . '.' . (($n >> 8) & 0xFF) . '.' . ($n & 0xFF);
            }
            for ($r = 0; $r < 12; $r++) {
                foreach ($phase as $ip) {
                    $accesses[] = $ip;
                }
            }
        }
        $counter = 0;
        $total = count($accesses);
        stats('trustedproxies:cache_eviction_phases', static function () use ($proxies, $accesses, $total, &$counter): void {
            $idx = $counter % $total;
            $counter++;
            $proxies->isTrusted($accesses[$idx]);
        }, $total, $rounds);
    },
    'csp' => static function (int $rounds): void {
        $accesses = [];
        for ($p = 0; $p < 6; $p++) {
            $phase = [];
            for ($i = 0; $i < 400; $i++) {
                $n = $p * 400 + $i;
                $phase[] = "default-src 'self'; img-src https://cdn{$n}.example.com; script-src 'self' 'nonce-abc{$n}'";
            }
            for ($r = 0; $r < 8; $r++) {
                foreach ($phase as $header) {
                    $accesses[] = $header;
                }
            }
        }
        $counter = 0;
        $total = count($accesses);
        stats('csp:parse_cache_eviction_phases', static function () use ($accesses, $total, &$counter): void {
            $idx = $counter % $total;
            $counter++;
            ContentSecurityPolicy::fromString($accesses[$idx]);
        }, $total, $rounds);
    },
    'room' => static function (int $rounds): void {
        require_once dirname(__DIR__, 2) . '/packages/websocket/tests/Support/ScriptedTransport.php';
        require_once dirname(__DIR__, 2) . '/packages/websocket/tests/Support/HubConnectionFixture.php';
        $hub = new Renesans\WebSocket\Hub\WebSocketHub();
        for ($i = 0; $i < 300; $i++) {
            $fixture = new Renesans\WebSocket\Tests\Support\HubConnectionFixture();
            $hub->join($fixture->connection, 'main');
        }
        $idx = 0;
        stats('websocket:room_join_with_300_connections', static function () use ($hub, &$idx): void {
            $fixture = new Renesans\WebSocket\Tests\Support\HubConnectionFixture();
            $hub->join($fixture->connection, 'side-' . $idx);
            $idx++;
        }, 300, $rounds);
    },
    'collections' => static function (int $rounds): void {
        $items = [];
        for ($i = 0; $i < 5000; $i++) {
            $items[] = new MicroBenchItem($i);
        }
        stats('collections:persistent_add_5000_unique', static function () use ($items): void {
            $collection = new PersistentCollection();
            foreach ($items as $item) {
                $collection->add($item);
            }
            if ($collection->count() !== count($items)) {
                throw new RuntimeException('count');
            }
        }, 1, $rounds);
        stats('collections:array_contains_5000', static function () use ($items): void {
            $collection = new ArrayCollection($items);
            $hits = 0;
            foreach ($items as $item) {
                if ($collection->contains($item)) {
                    $hits++;
                }
            }
            if ($hits !== count($items)) {
                throw new RuntimeException('hits');
            }
        }, 1, $rounds);
        stats('collections:persistent_contains_5000', static function () use ($items): void {
            $collection = new PersistentCollection();
            $collection->initializeWith($items);
            $hits = 0;
            foreach ($items as $item) {
                if ($collection->contains($item)) {
                    $hits++;
                }
            }
            if ($hits !== count($items)) {
                throw new RuntimeException('hits');
            }
        }, 1, $rounds);
    },
    'quic' => static function (int $rounds): void {
        $payload = '';
        for ($i = 0; $i < 16; $i++) {
            $payload .= FrameCodec::encode(new StreamFrame(4, $i * 64, \str_repeat('x', 64)));
        }
        stats('quic:frames_decode_16', static function () use ($payload): void {
            FrameCodec::decodeAll($payload);
        }, 5000, $rounds);

        $wire = PacketCodec::encode(new InitialPacket(
            PacketCodec::VERSION_1,
            ConnectionId::fromHex('8394c8f03e515708'),
            ConnectionId::empty(),
            packetNumber: 2,
            payload: $payload,
            packetNumberLength: 1,
        ));
        stats('quic:packet_decode_initial', static function () use ($wire): void {
            PacketCodec::decode($wire);
        }, 20000, $rounds);

        $dcid = ConnectionId::fromHex('8394c8f03e515708');
        $secrets = InitialSecrets::derive($dcid);
        $keys = $secrets->clientKeys();
        $initial = new InitialPacket(
            PacketCodec::VERSION_1,
            $dcid,
            ConnectionId::empty(),
            packetNumber: 2,
            payload: $payload,
            packetNumberLength: 4,
        );
        stats('quic:initial_secrets_derive', static function () use ($dcid): void {
            InitialSecrets::derive($dcid);
        }, 20000, $rounds);
        $protected = PacketCipher::protect($initial, $keys);
        stats('quic:packet_protect_initial', static function () use ($initial, $keys): void {
            PacketCipher::protect($initial, $keys);
        }, 5000, $rounds);
        stats('quic:packet_open_initial', static function () use ($protected, $keys): void {
            PacketCipher::open($protected, $keys);
        }, 5000, $rounds);

        $client = X25519::generate();
        $server = X25519::generate();
        stats('quic:tls_x25519_generate', static function (): void {
            X25519::generate();
        }, 1000, $rounds);
        stats('quic:tls_x25519_shared_secret', static function () use ($client, $server): void {
            $client->sharedSecret($server->publicKey);
        }, 2000, $rounds);

        $hello = new ClientHello(
            random: str_repeat("\x11", 32),
            extensions: [
                Tls13Extensions::supportedVersionsClient(),
                Tls13Extensions::supportedGroups(),
                Tls13Extensions::keyShareClient($client->publicKey),
                Tls13Extensions::alpn(['h3']),
            ],
        );
        $helloWire = $hello->encode();
        stats('quic:tls_client_hello_decode', static function () use ($helloWire): void {
            ClientHello::fromMessage(HandshakeMessage::decode($helloWire));
        }, 20000, $rounds);

        $early = Tls13KeySchedule::earlySecret();
        $shared = $client->sharedSecret($server->publicKey);
        $hash = Tls13KeySchedule::transcriptHash($helloWire);
        stats('quic:tls_handshake_secrets', static function () use ($early, $shared, $hash): void {
            $hs = Tls13KeySchedule::handshakeSecret($early, $shared);
            Tls13KeySchedule::clientHandshakeTrafficSecret($hs, $hash);
            Tls13KeySchedule::serverHandshakeTrafficSecret($hs, $hash);
        }, 20000, $rounds);

        $ecKey = @openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($ecKey !== false) {
            $csr = @openssl_csr_new(['commonName' => 'localhost'], $ecKey, ['digest_alg' => 'sha256']);
            $cert = $csr !== false ? @openssl_csr_sign($csr, null, $ecKey, 30, ['digest_alg' => 'sha256'], 12345) : false;

            if ($cert !== false) {
                $pem = '';

                if (\openssl_x509_export($cert, $pem)) {
                    $certificateMessage = new CertificateMessage([new CertificateEntry(X509::derFromPem($pem))]);
                    $scheme = CertificateVerify::ECDSA_SECP256R1_SHA256;
                    $verify = CertificateSigner::sign($hash, $ecKey, $scheme, true);
                    stats('quic:tls_certificate_sign', static function () use ($hash, $ecKey, $scheme): void {
                        CertificateSigner::sign($hash, $ecKey, $scheme, true);
                    }, 2000, $rounds);
                    stats('quic:tls_certificate_verify', static function () use ($certificateMessage, $verify, $hash): void {
                        CertificateVerifier::verify($certificateMessage, $verify, $hash, true);
                    }, 2000, $rounds);
                }
            }
        }
    },
    'webtransport' => static function (int $rounds): void {
        $ecKey = @openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($ecKey === false) {
            throw new RuntimeException('Failed to create EC key');
        }

        $csr = @openssl_csr_new(['commonName' => 'localhost'], $ecKey, ['digest_alg' => 'sha256']);
        $cert = $csr !== false ? @openssl_csr_sign($csr, null, $ecKey, 30, ['digest_alg' => 'sha256'], 12345) : false;
        $pem = '';
        if ($cert === false || !\openssl_x509_export($cert, $pem)) {
            throw new RuntimeException('Failed to create benchmark certificate');
        }

        $serverParameters = TransportParameters::defaults();
        $serverParameters->initialMaxStreamsBidi = 1000;
        $serverParameters->initialMaxStreamsUni = 1000;

        stats('quic:connection_handshake', static function () use ($pem, $ecKey): void {
            $client = \Renesans\Benchmarks\QuicBench::client(insecure: true);
            $server = QuicConnection::server($pem, $ecKey);
            pumpQuicConnections($client, $server, $client->start());
            if (!$client->isConnected() || !$server->isConnected()) {
                throw new RuntimeException('QUIC handshake failed');
            }
        }, 50, $rounds);

        $httpClient = \Renesans\Benchmarks\QuicBench::client(insecure: true);
        $httpServer = QuicConnection::server($pem, $ecKey, $serverParameters);
        $serverH3 = new Http3Connection($httpServer, true);
        $clientH3 = new Http3Connection($httpClient, false);
        $serverH3->onRequest(static function (Http3Request $request) use ($serverH3): void {
            $serverH3->respond($request->streamId, 200, ['content-type' => 'text/plain'], 'ok');
        });
        pumpQuicConnections($httpClient, $httpServer, $httpClient->start());
        if (!$clientH3->isReady() || !$serverH3->isReady()) {
            throw new RuntimeException('HTTP/3 handshake failed');
        }
        stats('http3:request_response', static function () use ($clientH3, $httpClient, $httpServer): void {
            $clientH3->request('GET', '/bench');
            pumpQuicConnections($httpClient, $httpServer);
        }, 100, $rounds);

        $setupWebTransport = static function () use ($pem, $ecKey, $serverParameters): array {
            $clientConnection = \Renesans\Benchmarks\QuicBench::client(insecure: true);
            $serverConnection = QuicConnection::server($pem, $ecKey, $serverParameters);
            $wtSettings = [
                Http3Setting::ENABLE_CONNECT_PROTOCOL => 1,
                Http3Setting::H3_DATAGRAM => 1,
                Http3Setting::WT_ENABLED => 1,
                Http3Setting::WT_INITIAL_MAX_DATA => 1_048_576,
                Http3Setting::WT_INITIAL_MAX_STREAMS_UNI => 1000,
                Http3Setting::WT_INITIAL_MAX_STREAMS_BIDI => 1000,
            ];
            $server3 = new Http3Connection($serverConnection, true, $wtSettings);
            $client3 = new Http3Connection($clientConnection, false, $wtSettings);
            $serverSession = null;
            $server3->onRequest(static function (Http3Request $request) use ($server3, &$serverSession): void {
                if ($request->protocol !== 'webtransport-h3') {
                    $server3->respond($request->streamId, 405);

                    return;
                }

                $session = $server3->acceptWebTransport($request);
                $serverSession = $session;
                $session->onStream(static function (WebTransportStream $stream): void {
                    $stream->onData(static function (string $data, bool $fin) use ($stream): void {
                        if ($stream->canWrite()) {
                            $stream->write('echo:' . $data, $fin);
                        }
                    });
                });
                $session->onDatagram(static function (string $data) use ($session): void {
                    $session->sendDatagram('echo:' . $data);
                });
            });
            pumpQuicConnections($clientConnection, $serverConnection, $clientConnection->start());
            $session = $client3->openWebTransportSession('localhost', '/bench');
            pumpQuicConnections($clientConnection, $serverConnection);

            if (!$session->isEstablished() || !$serverSession instanceof WebTransportSession) {
                throw new RuntimeException('WebTransport session setup failed');
            }

            return [$clientConnection, $serverConnection, $session, $serverSession];
        };

        stats('webtransport:session_establish', static function () use ($setupWebTransport): void {
            $setupWebTransport();
        }, 50, $rounds);

        [$clientConnection, $serverConnection, $session] = $setupWebTransport();
        stats('webtransport:stream_roundtrip', static function () use ($clientConnection, $serverConnection, $session): void {
            $stream = $session->openBidirectionalStream();
            $received = null;
            $stream->onData(static function (string $data, bool $fin) use (&$received): void {
                $received = [$data, $fin];
            });
            $stream->write('payload', true);
            pumpQuicConnections($clientConnection, $serverConnection);
            if ($received !== ['echo:payload', true]) {
                throw new RuntimeException('WebTransport stream echo failed');
            }
        }, 100, $rounds);

        $datagramReceived = null;
        $session->onDatagram(static function (string $data) use (&$datagramReceived): void {
            $datagramReceived = $data;
        });
        stats('webtransport:datagram_roundtrip', static function () use ($clientConnection, $serverConnection, $session, &$datagramReceived): void {
            $datagramReceived = null;
            $session->sendDatagram('ping');
            pumpQuicConnections($clientConnection, $serverConnection);
            if ($datagramReceived !== 'echo:ping') {
                throw new RuntimeException('WebTransport datagram echo failed');
            }
        }, 100, $rounds);
    },
    'quic-features' => static function (int $rounds): void {
        $ecKey = @\openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

        if ($ecKey === false) {
            throw new RuntimeException('Failed to create EC key');
        }

        $csr = @\openssl_csr_new(['commonName' => 'localhost'], $ecKey, ['digest_alg' => 'sha256']);
        $cert = $csr !== false ? @\openssl_csr_sign($csr, null, $ecKey, 30, ['digest_alg' => 'sha256'], 12345) : false;
        $pem = '';

        if ($cert === false || !\openssl_x509_export($cert, $pem)) {
            throw new RuntimeException('Failed to create benchmark certificate');
        }

        $serverParameters = TransportParameters::defaults();
        $serverParameters->initialMaxStreamsBidi = 1000;
        $serverParameters->initialMaxStreamsUni = 1000;

        $update = new KeyUpdate(true);
        $updateWire = $update->toMessage()->encode();
        $secret = \str_repeat("\x42", 32);
        stats('quic:tls_key_update_rotate', static function () use (&$secret, $updateWire): void {
            $decoded = KeyUpdate::fromMessage(HandshakeMessage::decode($updateWire));

            if (!$decoded->requestPeerUpdate) {
                throw new RuntimeException('KeyUpdate request flag lost');
            }

            $wire = $decoded->toMessage()->encode();
            $secret = Tls13KeySchedule::nextTrafficSecret($secret);
            Tls13KeySchedule::packetKeys($secret);

            if ($wire === '') {
                throw new RuntimeException('KeyUpdate encode failed');
            }
        }, 10000, $rounds);

        $store = new ServerTicketStore();
        $serverParams = TransportParameters::defaults(new ConnectionId('server'))->encode();
        $clientParams = TransportParameters::defaults(new ConnectionId('client'))->encode();
        $ticketServer = new Tls13Server($ecKey, $pem, CertificateVerify::ECDSA_SECP256R1_SHA256, 'h3', $serverParams, null, $store);
        $ticketClient = \Renesans\Benchmarks\QuicBench::tlsClient($clientParams, insecure: true);
        benchTlsHandshake($ticketClient, $ticketServer);
        $ticket = $ticketServer->issueNewSessionTicket(3600, 123, 4096);
        $ticketClient->receive($ticket->encode());
        $resumption = $ticketClient->resumptionTicket();

        if ($resumption === null) {
            throw new RuntimeException('Session ticket was not accepted by client');
        }

        stats('quic:tls_psk_resumption_handshake', static function () use ($ecKey, $pem, $serverParams, $clientParams, $store, $resumption): void {
            $server = new Tls13Server($ecKey, $pem, CertificateVerify::ECDSA_SECP256R1_SHA256, 'h3', $serverParams, null, $store);
            $client = \Renesans\Benchmarks\QuicBench::tlsClient($clientParams, insecure: true, resumptionTicket: $resumption);
            benchTlsHandshake($client, $server);
            $clientSecrets = $client->applicationSecrets();
            $serverSecrets = $server->applicationSecrets();

            if ($clientSecrets === null || $serverSecrets === null || !\hash_equals($clientSecrets->clientSecret, $serverSecrets->clientSecret)) {
                throw new RuntimeException('PSK resumption key mismatch');
            }
        }, 20, $rounds);

        $zeroStore = new ServerTicketStore();
        $zeroSeedClient = \Renesans\Benchmarks\QuicBench::client(insecure: true);
        $zeroSeedServer = QuicConnection::server($pem, $ecKey, $serverParameters, ticketStore: $zeroStore);
        pumpQuicConnections($zeroSeedClient, $zeroSeedServer, $zeroSeedClient->start());
        foreach ($zeroSeedServer->issueNewSessionTicket(3600, 0, 4096) as $ticketDatagram) {
            $zeroSeedClient->receiveDatagram($ticketDatagram);
        }
        $zeroTicket = $zeroSeedClient->resumptionTicket();

        if ($zeroTicket === null) {
            throw new RuntimeException('Failed to obtain resumption ticket for 0-RTT benchmark');
        }

        stats('quic:zero_rtt_handshake_and_early_data', static function () use ($pem, $ecKey, $serverParameters, $zeroTicket): void {
            $store = new ServerTicketStore();
            $store->store($zeroTicket->ticket, $zeroTicket->psk, 3600, $zeroTicket->maxEarlyDataSize);
            $client = \Renesans\Benchmarks\QuicBench::client(insecure: true, resumptionTicket: $zeroTicket);
            $server = QuicConnection::server($pem, $ecKey, $serverParameters, ticketStore: $store);
            $streamResult = null;
            $datagramResult = null;
            $server->onStreamData(static function (int $id, string $data, bool $fin) use (&$streamResult): void {
                $streamResult = [$id, $data, $fin];
            });
            $server->onDatagram(static function (string $data) use (&$datagramResult): void {
                $datagramResult = $data;
            });
            $initial = $client->start();
            $streamId = $client->openBidirectionalStream();
            $client->writeStream($streamId, 'early', true);
            $client->sendDatagram('early-dg');
            $early = $client->flush();
            $toClient = [];

            foreach ($initial as $datagram) {
                $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
            }

            foreach ($early as $datagram) {
                $server->receiveDatagram($datagram);
            }

            for ($round = 0; $round < 50; $round++) {
                $toServer = [];

                foreach ($toClient as $datagram) {
                    $toServer = [...$toServer, ...$client->receiveDatagram($datagram)];
                }

                $toServer = [...$toServer, ...$client->flush()];
                $toClient = [];

                foreach ($toServer as $datagram) {
                    $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
                }

                $toClient = [...$toClient, ...$server->flush()];

                if ($toClient === [] && $toServer === []) {
                    break;
                }
            }

            if (!$client->isConnected() || !$server->isConnected()
                || $streamResult !== [0, 'early', true]
                || $datagramResult !== 'early-dg') {
                throw new RuntimeException('0-RTT benchmark handshake/early data failed');
            }
        }, 30, $rounds);

        [$rootPem, $leafPem] = benchCertificateChain();
        $validator = CertificateValidator::fromPem($rootPem);
        $leafMessage = new CertificateMessage([new CertificateEntry(X509::derFromPem($leafPem))]);
        stats('quic:certificate_validation_chain', static function () use ($validator, $leafMessage): void {
            $validator->validate($leafMessage, 'localhost');
        }, 100, $rounds);

        $congestion = new CongestionController(12_000, 1200);
        $congestionCounter = 0;
        stats('quic:congestion_control_roundtrip', static function () use ($congestion, &$congestionCounter): void {
            $congestion->onPacketSent(1200);
            $congestion->onPacketsAcked(1200);
            $congestionCounter++;

            if ($congestionCounter % 100 === 0) {
                $congestion->onCongestionEvent();
            }

            if (!$congestion->canSend(1200)) {
                throw new RuntimeException('Congestion window rejected a valid packet');
            }
        }, 20000, $rounds);

        $pacer = new Pacer(12_000.0, 1.25, 0.0);
        $pacerCounter = 0;
        stats('quic:pacer_token_bucket', static function () use ($pacer, &$pacerCounter): void {
            $now = 100.0 + $pacerCounter++ * 0.00001;

            if ($pacer->canSend($now, 1000, 1_000_000.0)) {
                $pacer->onPacketSent(1000);
            }

            $pacer->onAck(1000);
            $pacer->delay($now, 1000, 1_000_000.0);
        }, 50000, $rounds);

        $cidClient = \Renesans\Benchmarks\QuicBench::client(insecure: true);
        $cidServer = QuicConnection::server($pem, $ecKey, $serverParameters);
        pumpQuicConnections($cidClient, $cidServer, $cidClient->start());
        stats('quic:cid_rotation_roundtrip', static function () use ($cidClient, $cidServer): void {
            $cidClient->issueNewConnectionId();
            pumpQuicConnections($cidClient, $cidServer);
            $retire = $cidServer->rotatePeerConnectionId();

            foreach ($retire as $datagram) {
                $cidClient->receiveDatagram($datagram);
            }
        }, 1000, $rounds);

        $pathClient = \Renesans\Benchmarks\QuicBench::client(insecure: true);
        $pathServer = QuicConnection::server($pem, $ecKey, $serverParameters);
        pumpQuicConnections($pathClient, $pathServer, $pathClient->start());
        $challengeCounter = 0;
        stats('quic:path_challenge_roundtrip', static function () use ($pathClient, $pathServer, &$challengeCounter): void {
            $challengeCounter++;
            $challenges = $pathServer->initiatePathChallenge(\pack('N', $challengeCounter) . \pack('N', $challengeCounter ^ 0x5A5A5A5A));

            foreach ($challenges as $datagram) {
                foreach ($pathClient->receiveDatagram($datagram) as $response) {
                    $pathServer->receiveDatagram($response);
                }
            }

            if (!$pathServer->isPathValidated()) {
                throw new RuntimeException('Path challenge was not validated');
            }
        }, 50, $rounds);

        stats('quic:loss_detection_retransmit_roundtrip', static function () use ($pem, $ecKey, $serverParameters): void {
            $lossClient = \Renesans\Benchmarks\QuicBench::client(insecure: true);
            $lossServer = QuicConnection::server($pem, $ecKey, $serverParameters);
            pumpQuicConnections($lossClient, $lossServer, $lossClient->start());
            $streamId = $lossClient->openBidirectionalStream();
            $payload = \str_repeat('L', 4000);
            $lossClient->writeStream($streamId, $payload, true);
            $datagrams = $lossClient->flush();

            if (\count($datagrams) < 4) {
                throw new RuntimeException('Expected four stream packets');
            }

            for ($index = 1; $index < \count($datagrams); $index++) {
                $lossServer->receiveDatagram($datagrams[$index]);
            }

            $retransmissions = [];

            foreach ($lossServer->onTimeout(\microtime(true) + 1.0) as $ack) {
                $retransmissions = [...$retransmissions, ...$lossClient->receiveDatagram($ack)];
            }

            if ($retransmissions === []) {
                throw new RuntimeException('Lost packet was not retransmitted');
            }

            foreach ($retransmissions as $datagram) {
                $lossServer->receiveDatagram($datagram);

                foreach ($lossClient->flush() as $outgoing) {
                    $lossServer->receiveDatagram($outgoing);
                }
            }

            foreach ($lossServer->onTimeout(\microtime(true) + 1.0) as $ack) {
                $lossClient->receiveDatagram($ack);
            }

            if ($lossServer->receivedStreamData($streamId) !== $payload) {
                throw new RuntimeException('Retransmitted stream data was not reassembled');
            }
        }, 10, $rounds);

        $qpackEncoder = new QPackEncoder(4096, true, 4);
        $qpackDecoder = new QPackDecoder(4096);
        $qpackHeaders = [['x-custom', 'www.example.com'], ['content-type', 'application/json']];
        $qpackStreamId = 0;
        stats('http3:qpack_dynamic_huffman_roundtrip', static function () use ($qpackEncoder, $qpackDecoder, $qpackHeaders, &$qpackStreamId): void {
            $qpackStreamId += 4;
            $block = $qpackEncoder->encode($qpackHeaders, $qpackStreamId);
            $qpackDecoder->feedEncoderStream($qpackEncoder->takeEncoderInstructions());
            $decoded = $qpackDecoder->decode($block, $qpackStreamId);
            $qpackEncoder->feedDecoderStream($qpackDecoder->takeDecoderInstructions());

            if ($decoded !== $qpackHeaders) {
                throw new RuntimeException('QPACK dynamic/Huffman roundtrip failed');
            }
        }, 5000, $rounds);

        $capsule = new Capsule(WebTransportCapsule::MAX_DATA, VarInt::encode(1_048_576));
        $capsuleWire = CapsuleCodec::encode($capsule);
        stats('webtransport:capsule_codec_roundtrip', static function () use ($capsuleWire): void {
            $offset = 0;
            $decoded = CapsuleCodec::decodeFrom($capsuleWire, $offset);

            if ($decoded === null || $offset !== \strlen($capsuleWire) || CapsuleCodec::encode($decoded) !== $capsuleWire) {
                throw new RuntimeException('Capsule codec roundtrip failed');
            }
        }, 20000, $rounds);

        [$flowClient, $flowServer, $flowSession, $flowServerSession] = benchSetupWebTransport($pem, $ecKey, $serverParameters);
        $flowCounter = 0;
        stats('webtransport:flow_control_capsules', static function () use ($flowClient, $flowServer, $flowSession, $flowServerSession, &$flowCounter): void {
            $flowCounter++;
            $flowServerSession->grantMaxData(1_048_576 + $flowCounter);
            $flowServerSession->grantMaxStreams(true, 1000 + $flowCounter);
            pumpQuicConnections($flowClient, $flowServer);

            if (!$flowSession->isEstablished()) {
                throw new RuntimeException('WebTransport session closed during flow control update');
            }
        }, 50, $rounds);

        [$resetClient, $resetServer, $resetSession] = benchSetupWebTransport($pem, $ecKey, $serverParameters);
        stats('webtransport:reset_stream_at_roundtrip', static function () use ($resetClient, $resetServer, $resetSession): void {
            $stream = $resetSession->openBidirectionalStream();
            $stream->write('partial', false);
            $stream->reset(7);
            pumpQuicConnections($resetClient, $resetServer);

            if (!$resetServer->isStreamReset($stream->streamId)) {
                throw new RuntimeException('RESET_STREAM_AT did not reach peer');
            }
        }, 30, $rounds);

        stats('webtransport:early_stream_datagram_setup', static function () use ($pem, $ecKey, $serverParameters): void {
            $wtSettings = [
                Http3Setting::ENABLE_CONNECT_PROTOCOL => 1,
                Http3Setting::H3_DATAGRAM => 1,
                Http3Setting::WT_ENABLED => 1,
                Http3Setting::WT_INITIAL_MAX_DATA => 1_048_576,
                Http3Setting::WT_INITIAL_MAX_STREAMS_UNI => 1000,
                Http3Setting::WT_INITIAL_MAX_STREAMS_BIDI => 1000,
            ];
            $clientConnection = \Renesans\Benchmarks\QuicBench::client(insecure: true);
            $serverConnection = QuicConnection::server($pem, $ecKey, $serverParameters);
            $server3 = new Http3Connection($serverConnection, true, $wtSettings);
            $client3 = new Http3Connection($clientConnection, false, $wtSettings);
            $serverSession = null;
            $earlyStream = null;
            $earlyDatagram = null;
            $server3->onRequest(static function (Http3Request $request) use ($server3, &$serverSession, &$earlyStream, &$earlyDatagram): void {
                if ($request->protocol !== 'webtransport-h3') {
                    $server3->respond($request->streamId, 405);

                    return;
                }

                $serverSession = $server3->acceptWebTransport($request);
                $serverSession->onStream(static function (WebTransportStream $stream) use (&$earlyStream): void {
                    $stream->onData(static function (string $data, bool $fin) use (&$earlyStream): void {
                        $earlyStream = [$data, $fin];
                    });
                });
                $serverSession->onDatagram(static function (string $data) use (&$earlyDatagram): void {
                    $earlyDatagram = $data;
                });
            });
            pumpQuicConnections($clientConnection, $serverConnection, $clientConnection->start());
            $session = $client3->openWebTransportSession('localhost', '/wt');
            $stream = $session->openBidirectionalStream();
            $stream->write('early', true);
            $session->sendDatagram('early-datagram');
            $datagrams = $clientConnection->flush();

            if (\count($datagrams) < 2) {
                throw new RuntimeException('Expected early WebTransport datagrams');
            }

            for ($index = 1; $index < \count($datagrams); $index++) {
                $serverConnection->receiveDatagram($datagrams[$index]);
            }

            $serverConnection->receiveDatagram($datagrams[0]);
            pumpQuicConnections($clientConnection, $serverConnection);

            if (!$serverSession instanceof WebTransportSession
                || !$serverSession->isEstablished()
                || $earlyStream !== ['early', true]
                || $earlyDatagram !== 'early-datagram') {
                throw new RuntimeException('Early WebTransport stream/datagram buffering failed');
            }
        }, 10, $rounds);
    },
    'loop-primitives' => static function (int $rounds): void {
        $callback = static function (): void {
        };
        stats('eventloop:timer_take_callback', static function () use ($callback): void {
            $queue = new \Renesans\EventLoop\Internal\TimerQueue();

            for ($i = 0; $i < 1000; $i++) {
                $queue->schedule(0, 1000 + $i, $callback);
            }

            $queue->collectDue(2000);

            while ($queue->takeNextDueCallback() !== null) {
            }
        }, 50, $rounds, ['ops_per_iteration' => 1000]);

        stats('eventloop:callback_queue_drain', static function () use ($callback): void {
            $queue = new \Renesans\EventLoop\Internal\CallbackQueue();

            for ($i = 0; $i < 1000; $i++) {
                $queue->push($callback);
            }

            while ($queue->shift() !== null) {
            }
        }, 50, $rounds, ['ops_per_iteration' => 1000]);

        stats('coroutine:waiter_queue_fifo', static function (): void {
            $queue = new \Renesans\Coroutine\Internal\WaiterQueue();

            for ($i = 0; $i < 1000; $i++) {
                $queue->push($i, $i);
            }

            while ($queue->pop() !== null) {
            }
        }, 50, $rounds, ['ops_per_iteration' => 1000]);
    },
    'rejected-candidates' => static function (int $rounds): void {
        $profiles = [];
        for ($i = 0; $i < 5000; $i++) {
            $profiles[] = new RequestProfile(
                token: 'tok-' . $i,
                method: 'GET',
                path: '/p/' . $i,
                status: 200,
                startedAt: 1.0,
                finishedAt: 1.001,
                durationMs: 1.0,
                memoryPeakBytes: 1024,
                route: '/p/{id}',
                handler: null,
                controller: null,
                requestId: null,
                traceId: null,
                middleware: [],
                sqlQueries: [],
                sqlDurationMs: 0.0,
                httpRequests: [],
                httpDurationMs: 0.0,
                queueOperations: [],
                queueDurationMs: 0.0,
                logs: [],
                config: [],
                timeline: [],
            );
        }
        $store = new InMemoryProfileStore(50, 300.0);
        $i = 0;
        stats('profilestore:save_eviction', static function () use ($store, $profiles, &$i): void {
            $store->save($profiles[$i % 5000]);
            $i++;
        }, 30000, $rounds);

        $expressions = [];
        for ($i = 0; $i < 1440; $i++) {
            $expressions[] = sprintf('%d %d * * *', $i % 60, intdiv($i, 60) % 24);
        }
        $counter = 0;
        CronExpression::flushCaches();
        stats('cron:parse_cache_eviction', static function () use ($expressions, &$counter): void {
            $idx = $counter % 128;
            $phase = intdiv($counter, 128 * 10) % 8;
            $counter++;
            CronExpression::parse($expressions[$phase * 128 + $idx]);
        }, 10240, $rounds);
        CronExpression::flushCaches();

        $hist = new Histogram('bench_hist', 'bench', [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0, 10.0]);
        $handle = $hist->withLabels(['method' => 'GET', 'route' => '/bench']);
        $i = 0;
        stats('histogram:observe', static function () use ($handle, &$i): void {
            $handle->observe(($i++ % 100) / 1000);
        }, 200000, $rounds);
    },
    'webdav' => static function (int $rounds): void {
        $directory = \sys_get_temp_dir() . '/renesans-micro-webdav-' . \bin2hex(\random_bytes(4));
        $backend = new \Renesans\WebDav\LocalDavBackend($directory);
        $streams = new \Renesans\Http\Message\StreamFactory();
        $backend->write('/large.bin', $streams->createStream(\str_repeat('x', 1048576)));
        try {
            stats('webdav:local_stat_metadata_etag_1mb', static function () use ($backend): void {
                $backend->stat('/large.bin');
            }, 20000, $rounds);
        } finally {
            @\unlink($directory . '/large.bin');
            @\rmdir($directory);
        }
    },
    'webauthn' => static function (int $rounds): void {
        $clock = static fn (): int => 1700000000;
        $options = new \Renesans\WebAuthn\WebAuthnOptions(
            rpId: 'example.com',
            rpName: 'Example RP',
            allowedOrigins: ['https://example.com'],
            clock: $clock,
        );
        $store = new \Renesans\WebAuthn\InMemoryCredentialStore($clock);
        $challenges = new \Renesans\WebAuthn\InMemoryChallengeStore($clock);
        $manager = new \Renesans\WebAuthn\WebAuthnManager($options, $store, $challenges);
        stats('webauthn:begin_authentication_options', static function () use ($manager): void {
            $manager->beginAuthentication('user-cache');
        }, 3000, $rounds);
    },
    'twofactor' => static function (int $rounds): void {
        $manager = new \Renesans\TwoFactor\RecoveryCodeManager(
            new \Renesans\Password\PasswordHasher(new \Renesans\Password\PasswordHasherOptions(
                memoryCost: 1024,
                timeCost: 1,
                threads: 1,
                bcryptCost: 4,
            )),
            new \Renesans\TwoFactor\RecoveryCodeOptions(count: 10, length: 10, segments: 2),
        );
        $generated = $manager->generate();
        $hashes = $generated->hashedCodes;
        $plain = $generated->plainCodes[7];
        stats('twofactor:recovery_verify_10_hashes', static function () use ($manager, $plain, $hashes): void {
            $manager->verify($plain, $hashes);
        }, 20000, $rounds);
        $totp = new \Renesans\TwoFactor\Totp();
        $secret = '12345678901234567890';
        $code = $totp->codeAt($secret, 1700000000);
        stats('twofactor:totp_verify_window1', static function () use ($totp, $secret, $code): void {
            $totp->verify($secret, $code, 1700000000, 1);
        }, 50000, $rounds);
    },
    'webhooks' => static function (int $rounds): void {
        $signer = new \Renesans\Webhooks\WebhookSigner();
        $secret = new \Renesans\Webhooks\WebhookSecret(\str_repeat('s', 32));
        $body = '{"id":"wh-bench","event":"user.created","created_at":1700000000,"data":{"id":1}}';
        $signature = $signer->sign($secret, 'wh-bench', $body, 1700000000);
        stats('webhooks:sign_verify_sha256', static function () use ($signer, $secret, $body, $signature): void {
            $signer->verify($secret, 'wh-bench', $body, '1700000000', $signature, 1700000000);
        }, 50000, $rounds);

        $path = \sys_get_temp_dir() . '/renesans-micro-webhooks-' . \bin2hex(\random_bytes(4)) . '/deliveries.json';
        $deliveryStore = new \Renesans\Webhooks\JsonFileWebhookDeliveryStore($path);
        for ($i = 0; $i < 50; $i++) {
            $deliveryStore->save(new \Renesans\Webhooks\WebhookDeliveryRecord(
                deliveryId: 'del-' . $i,
                webhookId: 'wh-' . $i,
                endpointId: 'ep-1',
                event: 'user.created',
                payload: $body,
                attempts: 1,
                maxAttempts: 3,
                nextAttemptAt: 1700000000,
                lastStatusCode: 500,
                lastError: 'HTTP 500',
                terminal: false,
                createdAt: 1700000000,
                updatedAt: 1700000000,
            ));
        }
        try {
            stats('webhooks:json_delivery_find_cached', static function () use ($deliveryStore): void {
                $deliveryStore->find('del-25');
            }, 10000, $rounds);
        } finally {
            $dir = \dirname($path);
            foreach (\glob($dir . '/*') ?: [] as $file) {
                @\unlink($file);
            }
            @\rmdir($dir);
        }
    },
    'testing' => static function (int $rounds): void {
        $router = new Router();
        $router->get('/health', static fn (): ResponseInterface => new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'));
        $client = \Renesans\Testing\TestClient::fromRouter($router, baseUri: 'http://localhost');
        stats('testing:testclient_get_json', static function () use ($client): void {
            $client->get('/health');
        }, 20000, $rounds);
    },
];

$args = array_slice($argv, 1);
$mode = 'full';
$rounds = null;
$selected = [];
foreach ($args as $arg) {
    if (str_starts_with($arg, '--rounds=')) {
        $rounds = max(1, (int) substr($arg, 9));
        continue;
    }
    if (str_starts_with($arg, '--mode=')) {
        $value = substr($arg, 7);
        if ($value !== 'quick' && $value !== 'full') {
            fwrite(STDERR, "Unknown mode: {$value}\n");
            exit(2);
        }
        $mode = $value;
        continue;
    }
    if ($arg === '--quick') {
        $mode = 'quick';
        continue;
    }
    if ($arg === '--list') {
        echo implode("\n", array_keys($cases)), "\n";
        exit(0);
    }
    if ($arg === '--self-test') {
        $expectations = [
            [[5.0], 5.0],
            [[5.0, 1.0], 3.0],
            [[1.0, 3.0, 2.0], 2.0],
            [[10.0, 2.0, 8.0, 4.0], 6.0],
            [[1.0, 2.0, 100.0, 3.0], 2.5],
        ];

        foreach ($expectations as [$values, $expected]) {
            $actual = median($values);

            if (abs($actual - $expected) > 1e-9) {
                fwrite(STDERR, sprintf(
                    "median self-test failed for [%s]: expected %.6f, got %.6f\n",
                    implode(', ', array_map('strval', $values)),
                    $expected,
                    $actual,
                ));
                exit(1);
            }
        }

        $summary = \Renesans\Benchmarks\Stats::summary([100.0, 90.0, 110.0]);
        if (abs($summary['median'] - 100.0) > 1e-9 || abs($summary['min'] - 90.0) > 1e-9 || abs($summary['max'] - 110.0) > 1e-9 || $summary['stdev_percent'] <= 0.0) {
            fwrite(STDERR, "stats summary self-test failed\n");
            exit(1);
        }
        if (\Renesans\Benchmarks\BenchmarkRunner::roundsForMode('quick') < 3 || \Renesans\Benchmarks\BenchmarkRunner::roundsForMode('full') < 5) {
            fwrite(STDERR, "rounds self-test failed\n");
            exit(1);
        }
        if (\Renesans\Benchmarks\QuicBench::SERVER_NAME !== 'localhost') {
            fwrite(STDERR, "quic helper self-test failed\n");
            exit(1);
        }

        $quickRun = \Renesans\Benchmarks\BenchmarkRunner::measure(static function (): void {
            $x = 1 + 1;
        }, ['mode' => 'quick', 'budget' => 0.015, 'warmup' => 1]);
        if (($quickRun['rounds'] ?? 0) < 3 || ($quickRun['mode'] ?? '') !== 'quick' || !isset($quickRun['stdev_percent'], $quickRun['min_ops_per_sec'], $quickRun['max_ops_per_sec'], $quickRun['warmup_iterations'])) {
            fwrite(STDERR, "benchmark runner quick self-test failed\n");
            exit(1);
        }
        $fullRun = \Renesans\Benchmarks\BenchmarkRunner::measure(static function (): void {
            $x = 1 + 1;
        }, ['mode' => 'full', 'budget' => 0.02, 'warmup' => 1]);
        if (($fullRun['rounds'] ?? 0) < 5 || ($fullRun['mode'] ?? '') !== 'full') {
            fwrite(STDERR, "benchmark runner full self-test failed\n");
            exit(1);
        }
        $adapterSingle = \Renesans\Benchmarks\BenchmarkRunner::adapterRecord([
            'benchmark' => 'adapter_single',
            'ops' => 10,
            'seconds' => 1.0,
            'ops_per_sec' => 10.0,
        ], 'quick');
        if (($adapterSingle['rounds'] ?? 0) !== 1 || ($adapterSingle['repeats'] ?? 0) !== 1 || !array_key_exists('stdev_percent', $adapterSingle) || $adapterSingle['stdev_percent'] !== null || ($adapterSingle['repeatable'] ?? true) !== false || ($adapterSingle['single_run'] ?? false) !== true) {
            fwrite(STDERR, "adapterRecord single-run honesty self-test failed\n");
            exit(1);
        }
        $adapterSingleWithLatency = \Renesans\Benchmarks\BenchmarkRunner::adapterRecord([
            'benchmark' => 'adapter_single_latency',
            'ops' => 10,
            'seconds' => 1.0,
            'ops_per_sec' => 10.0,
        ], 'full', array_fill(0, 100, 1.0));
        if (($adapterSingleWithLatency['rounds'] ?? 0) !== 1 || !array_key_exists('stdev_percent', $adapterSingleWithLatency) || $adapterSingleWithLatency['stdev_percent'] !== null) {
            fwrite(STDERR, "adapterRecord latency must not fabricate rounds\n");
            exit(1);
        }
        $adapterReal = \Renesans\Benchmarks\BenchmarkRunner::adapterRecord([
            'benchmark' => 'adapter_real',
            'ops' => 30,
            'seconds' => 0.3,
            'ops_per_sec' => 100.0,
        ], 'quick', [], 0, 0.0, [100.0, 120.0, 80.0]);
        if (($adapterReal['rounds'] ?? 0) !== 3 || ($adapterReal['repeats'] ?? 0) !== 3 || abs((float) ($adapterReal['ops_per_sec'] ?? 0) - 100.0) > 0.01 || abs((float) ($adapterReal['min_ops_per_sec'] ?? 0) - 80.0) > 0.01 || abs((float) ($adapterReal['max_ops_per_sec'] ?? 0) - 120.0) > 0.01 || (float) ($adapterReal['stdev_percent'] ?? 0) <= 0.0 || ($adapterReal['repeatable'] ?? false) !== true) {
            fwrite(STDERR, "adapterRecord real rounds self-test failed\n");
            exit(1);
        }
        $wrk = \Renesans\Benchmarks\WrkBenchmark::parse("Requests/sec: 1000.00\nNon-2xx or 3xx responses: 2\nSocket errors: connect 1, read 0, timeout 0, write 0\nVALIDATION_ERRORS 3\n");
        if (($wrk['fields']['errors'] ?? 0) !== 6 || $wrk['warnings'] === []) {
            fwrite(STDERR, "wrk validation self-test failed\n");
            exit(1);
        }
        $env = \Renesans\Benchmarks\Environment::capture();
        foreach (['php_version', 'sapi', 'zts', 'cpu_count', 'load_average', 'noisy', 'opcache', 'opcache_jit_on', 'competitors', 'php_flags'] as $field) {
            if (!array_key_exists($field, $env)) {
                fwrite(STDERR, "environment self-test failed: missing {$field}\n");
                exit(1);
            }
        }

        echo "median/stats/rounds/runner/wrk/environment/quic self-test OK\n";
        exit(0);
    }
    if ($arg === 'all') {
        $selected = array_keys($cases);
        continue;
    }
    $selected[] = $arg;
}

$rounds ??= \Renesans\Benchmarks\BenchmarkRunner::roundsForMode($mode);
$GLOBALS['benchMode'] = $mode;

if ($selected === []) {
    fwrite(STDERR, "Укажите case, all или --list\n");
    exit(2);
}

foreach ($selected as $case) {
    if (!isset($cases[$case])) {
        fwrite(STDERR, "Неизвестный case: {$case}\n");
        exit(2);
    }
    $cases[$case]($rounds);
}
