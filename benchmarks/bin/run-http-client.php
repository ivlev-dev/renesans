<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/src/HttpClientMetrics.php';
require_once dirname(__DIR__) . '/src/Stats.php';

use Renesans\Benchmarks\BenchmarkRunner;
use Renesans\Benchmarks\Environment;
use Renesans\Benchmarks\HttpClientMetrics;
use Renesans\Benchmarks\PhpCommand;
use Renesans\Benchmarks\ProcessRunner;
use Renesans\Benchmarks\Report;
use Renesans\Benchmarks\Result;
use Renesans\Benchmarks\TlsFixture;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;
use Time\Duration;

use function Renesans\Coroutine\async;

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
    $command = PhpCommand::script($baseDir . '/bin/servers/http/renesans.php', $args);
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
 * @return array{result: array<string, mixed>, serverOutput: string}
 */
function runSequential(
    string $url,
    int $requests,
    int $warmup,
    bool $blocking,
    HttpClientOptions $options,
    string $expectedProtocol = '1.1',
): array {
    $loop = new EventLoop();
    Loop::set($loop);
    $client = new HttpClient($options, $loop);
    $result = null;

    try {
        for ($i = 0; $i < $warmup; $i++) {
            $client->sendRequest(new Request('GET', $url));
        }

        $rtts = [];
        $errors = 0;
        $firstError = null;
        $attempts = 0;
        $start = hrtime(true);

        if ($blocking) {
            for ($i = 0; $i < $requests; $i++) {
                $attempts++;
                $t0 = hrtime(true);
                $success = false;

                try {
                    $response = $client->sendRequest(new Request('GET', $url));

                    if ($response->getStatusCode() === 200 && ($expectedProtocol === '' || $response->getProtocolVersion() === $expectedProtocol)) {
                        $success = true;
                    } else {
                        $errors++;
                    }
                } catch (Throwable $error) {
                    $errors++;
                    $firstError ??= sprintf(
                        '%.1fms %s: %s',
                        (hrtime(true) - $t0) / 1e6,
                        $error::class,
                        $error->getMessage(),
                    );
                }

                if ($success) {
                    $rtts[] = (hrtime(true) - $t0) / 1e6;
                }
            }
        } else {
            $future = async(static function () use ($client, $url, $requests, $expectedProtocol, &$rtts, &$errors, &$firstError, &$attempts): void {
                for ($i = 0; $i < $requests; $i++) {
                    $attempts++;
                    $t0 = hrtime(true);
                    $success = false;

                    try {
                        $response = $client->sendRequest(new Request('GET', $url));

                        if ($response->getStatusCode() === 200 && ($expectedProtocol === '' || $response->getProtocolVersion() === $expectedProtocol)) {
                            $success = true;
                        } else {
                            $errors++;
                        }
                    } catch (Throwable $error) {
                        $errors++;
                        $firstError ??= sprintf(
                            '%.1fms %s: %s',
                            (hrtime(true) - $t0) / 1e6,
                            $error::class,
                            $error->getMessage(),
                        );
                    }

                    if ($success) {
                        $rtts[] = (hrtime(true) - $t0) / 1e6;
                    }
                }
            });
            awaitFuture($future, $loop);
        }

        $seconds = (hrtime(true) - $start) / 1e9;
        $result = HttpClientMetrics::summarize($rtts, $seconds, $attempts, $errors);

        if ($firstError !== null) {
            $result['first_error'] = $firstError;
        }
    } finally {
        $client->close();
        Loop::reset();
    }

    return ['result' => $result ?? HttpClientMetrics::summarize([], 0.0, 0, 1), 'serverOutput' => ''];
}

/**
 * @return array{result: array<string, mixed>, serverOutput: string}
 */
function runConcurrent(
    string $url,
    int $requests,
    int $concurrency,
    int $warmup,
    HttpClientOptions $options,
    string $expectedProtocol = '1.1',
): array {
    $loop = new EventLoop();
    Loop::set($loop);
    $client = new HttpClient($options, $loop);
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

            $futures[] = async(static function () use ($client, $url, $count, $expectedProtocol): array {
                $rtts = [];
                $errors = 0;
                $firstError = null;
                $attempts = 0;

                for ($j = 0; $j < $count; $j++) {
                    $attempts++;
                    $t0 = hrtime(true);
                    $success = false;

                    try {
                        $response = $client->sendRequest(new Request('GET', $url));

                        if ($response->getStatusCode() === 200 && ($expectedProtocol === '' || $response->getProtocolVersion() === $expectedProtocol)) {
                            $success = true;
                        } else {
                            $errors++;
                        }
                    } catch (Throwable $error) {
                        $errors++;
                        $firstError ??= sprintf(
                            '%.1fms %s: %s',
                            (hrtime(true) - $t0) / 1e6,
                            $error::class,
                            $error->getMessage(),
                        );
                    }

                    if ($success) {
                        $rtts[] = (hrtime(true) - $t0) / 1e6;
                    }
                }

                return [
                    'rtts' => $rtts,
                    'errors' => $errors,
                    'attempts' => $attempts,
                    'firstError' => $firstError,
                ];
            });
        }

        $chunks = awaitFuture(Future::all($futures), $loop);
        $seconds = (hrtime(true) - $start) / 1e9;
        $allRtts = [];
        $errors = 0;
        $firstError = null;
        $attempts = 0;

        foreach ($chunks as $chunk) {
            $errors += $chunk['errors'];
            $attempts += $chunk['attempts'];
            array_push($allRtts, ...$chunk['rtts']);

            if ($firstError === null && $chunk['firstError'] !== null) {
                $firstError = $chunk['firstError'];
            }
        }

        $result = HttpClientMetrics::summarize($allRtts, $seconds, $attempts, $errors);

        if ($firstError !== null) {
            $result['first_error'] = $firstError;
        }
    } finally {
        $client->close();
        Loop::reset();
    }

    return ['result' => $result ?? HttpClientMetrics::summarize([], 0.0, 0, 1), 'serverOutput' => ''];
}

/**
 * @return array{result: array<string, mixed>}
 */
function runCurlMulti(string $url, int $requests, int $concurrency, int $warmup, bool $tls): array
{
    if (!function_exists('curl_multi_init')) {
        return ['result' => ['skipped' => true, 'reason' => 'ext-curl is not loaded']];
    }

    $single = curl_init($url);
    curl_setopt($single, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($single, CURLOPT_TIMEOUT, 5);
    if ($tls) {
        curl_setopt($single, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($single, CURLOPT_SSL_VERIFYHOST, 0);
    }
    curl_exec($single);

    $started = hrtime(true);
    $attempts = 0;
    $errors = 0;
    $successful = 0;
    $rtts = [];

    while ($attempts < $requests) {
        $multi = curl_multi_init();
        $handles = [];
        $batch = min($concurrency, $requests - $attempts);

        for ($i = 0; $i < $batch; $i++) {
            $handle = curl_init($url);
            curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($handle, CURLOPT_TIMEOUT, 5);
            if ($tls) {
                curl_setopt($handle, CURLOPT_SSL_VERIFYPEER, false);
                curl_setopt($handle, CURLOPT_SSL_VERIFYHOST, 0);
            }
            curl_multi_add_handle($multi, $handle);
            $handles[] = $handle;
        }

        do {
            $status = curl_multi_exec($multi, $running);
            if ($running > 0) {
                curl_multi_select($multi, 0.05);
            }
        } while ($running > 0 && $status === CURLM_OK);

        foreach ($handles as $handle) {
            $attempts++;
            $body = curl_multi_getcontent($handle);
            $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

            if ($code === 200 && $body === 'OK') {
                $successful++;
            } else {
                $errors++;
            }

            curl_multi_remove_handle($multi, $handle);
        }

        curl_multi_close($multi);
    }

    $seconds = (hrtime(true) - $started) / 1e9;

    return ['result' => [
        'seconds' => round(max($seconds, PHP_FLOAT_EPSILON), 6),
        'ops_per_sec' => round($successful / max($seconds, PHP_FLOAT_EPSILON), 2),
        'rtt_avg_ms' => null,
        'rtt_p50_ms' => null,
        'rtt_p99_ms' => null,
        'attempts' => $attempts,
        'successful' => $successful,
        'total' => $attempts,
        'errors' => $errors,
    ]];
}

/**
 * @return array{result: array<string, mixed>}
 */
function runReactPhpClient(string $url, int $requests, int $concurrency, int $warmup, bool $tls): array
{
    if (!class_exists('React\\Http\\Browser') || !class_exists('React\\Socket\\Connector')) {
        return ['result' => ['skipped' => true, 'reason' => 'react/http is not installed']];
    }

    $loop = React\EventLoop\Loop::get();
    $connector = $tls
        ? new React\Socket\Connector(['tls' => ['verify_peer' => false, 'verify_peer_name' => false]], $loop)
        : new React\Socket\Connector([], $loop);
    $browser = (new React\Http\Browser($connector, $loop))->withTimeout(5.0)->withFollowRedirects(false);

    $runBatch = static function (array $urls) use ($browser, $loop): array {
        $promises = [];

        foreach ($urls as $url) {
            $promises[] = $browser->get($url);
        }

        $settled = false;
        $values = [];

        React\Promise\all($promises)->then(
            static function (array $responses) use (&$settled, &$values, $loop): void {
                $values = $responses;
                $settled = true;
                $loop->stop();
            },
            static function (mixed $error) use (&$settled, &$values, $loop): void {
                $values = $error;
                $settled = true;
                $loop->stop();
            },
        );

        $loop->run();
        $successful = 0;
        $errors = 0;
        $rtts = [];

        if ($settled && is_array($values)) {
            foreach ($values as $response) {
                if ($response instanceof \Psr\Http\Message\ResponseInterface && $response->getStatusCode() === 200 && (string) $response->getBody() === 'OK') {
                    $successful++;
                } else {
                    $errors++;
                }
            }
        } else {
            $errors = count($urls);
        }

        return ['successful' => $successful, 'errors' => $errors, 'rtts' => $rtts];
    };

    if ($warmup > 0) {
        $warmupUrls = array_fill(0, min($warmup, $concurrency), $url);
        $runBatch($warmupUrls);
    }

    $start = hrtime(true);
    $attempts = 0;
    $successful = 0;
    $errors = 0;
    $remaining = $requests;

    while ($remaining > 0) {
        $batch = min($concurrency, $remaining);
        $urls = array_fill(0, $batch, $url);
        $outcome = $runBatch($urls);
        $attempts += $batch;
        $successful += $outcome['successful'];
        $errors += $outcome['errors'];
        $remaining -= $batch;
    }

    $seconds = (hrtime(true) - $start) / 1e9;

    return ['result' => [
        'seconds' => round(max($seconds, PHP_FLOAT_EPSILON), 6),
        'ops_per_sec' => round($successful / max($seconds, PHP_FLOAT_EPSILON), 2),
        'rtt_avg_ms' => null,
        'rtt_p50_ms' => null,
        'rtt_p99_ms' => null,
        'attempts' => $attempts,
        'successful' => $successful,
        'total' => $attempts,
        'errors' => $errors,
    ]];
}

/**
 * @return array{result: array<string, mixed>}
 */
function runOpenSwooleClient(string $url, int $requests, int $concurrency, int $warmup, bool $tls): array
{
    if (!extension_loaded('openswoole') || !class_exists('OpenSwoole\\Coroutine\\Http\\Client')) {
        return ['result' => ['skipped' => true, 'reason' => 'openswoole coroutine client is not available']];
    }

    $parts = parse_url($url);
    if (!is_array($parts) || !isset($parts['host'], $parts['port'])) {
        return ['result' => ['skipped' => true, 'reason' => 'invalid URL for openswoole client']];
    }

    $host = (string) $parts['host'];
    $port = (int) $parts['port'];
    $scheme = (string) ($parts['scheme'] ?? 'http');
    $path = (string) ($parts['path'] ?? '/');
    $scheduler = new OpenSwoole\Coroutine\Scheduler();
    $result = null;

    $scheduler->add(static function () use ($host, $port, $scheme, $path, $requests, $concurrency, $warmup, $tls, &$result): void {
        $warmClient = new OpenSwoole\Coroutine\Http\Client($host, $port, $scheme === 'https');
        $warmClient->set(['timeout' => 5.0, 'ssl_verify_peer' => !$tls]);
        for ($i = 0; $i < $warmup; $i++) {
            $warmClient->get($path);
        }
        $warmClient->close();

        $perWorker = intdiv($requests, $concurrency);
        $remainder = $requests % $concurrency;
        $start = hrtime(true);
        $rtts = [];
        $errors = 0;
        $attempts = 0;
        $channel = new OpenSwoole\Coroutine\Channel($concurrency);
        $workers = 0;

        for ($i = 0; $i < $concurrency; $i++) {
            $count = $perWorker + ($i < $remainder ? 1 : 0);

            if ($count === 0) {
                continue;
            }
            $workers++;

            OpenSwoole\Coroutine::create(static function () use ($host, $port, $path, $count, &$rtts, &$errors, &$attempts, $channel, $tls): void {
                $client = new OpenSwoole\Coroutine\Http\Client($host, $port, $tls);
                $client->set(['timeout' => 5.0, 'keep_alive' => true]);

                for ($j = 0; $j < $count; $j++) {
                    $t0 = hrtime(true);
                    $client->get($path);
                    $attempts++;
                    if ($client->statusCode === 200 && $client->body === 'OK') {
                        $rtts[] = (hrtime(true) - $t0) / 1e6;
                    } else {
                        $errors++;
                    }
                }

                $client->close();
                $channel->push(true);
            });
        }

        for ($i = 0; $i < $workers; $i++) {
            $channel->pop(30.0);
        }

        $seconds = (hrtime(true) - $start) / 1e9;
        $result = HttpClientMetrics::summarize($rtts, $seconds, $attempts, $errors);
    });

    $scheduler->start();

    return ['result' => $result ?? HttpClientMetrics::summarize([], 0.0, 0, 1)];
}

$options = Result::parseOptions($argv);

if (isset($options['help'])) {
    echo <<<'TXT'
    Usage: php bin/run-http-client.php [options]

      --quick              quick mode: smaller parameters, 3 repeats instead of 5
      --mode=quick|full    explicit mode (quick/full); --quick is legacy alias
      --requests=20000     requests per scenario per round
      --concurrency=50     concurrent workers for concurrent scenario
      --warmup=100         warmup requests per scenario
      --repeats=5          measured rounds per scenario (default: 3 quick, 5 full)
      --h2c                add HTTP/2 cleartext (prior knowledge) scenarios
      --tls, --https       add HTTPS/ALPN scenarios (HTTP/1.1 and HTTP/2 over TLS)
      --competitors        add curl-multi/ReactPHP/OpenSwoole comparator scenarios when available
      --port=9311          port for the local benchmark HTTP server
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
$requests = Result::intOption($options, 'requests', $quick ? 5000 : 20000);
$concurrency = Result::intOption($options, 'concurrency', $quick ? 20 : 50);
$warmup = Result::intOption($options, 'warmup', $quick ? 50 : 100);
$repeats = Result::intOption($options, 'repeats', BenchmarkRunner::roundsForMode($mode));
$port = Result::intOption($options, 'port', 9311);
$h2c = isset($options['h2c']);
$tls = isset($options['tls']) || isset($options['https']);
$competitors = isset($options['competitors']);

if ($requests < 1 || $concurrency < 1 || $warmup < 0 || $port < 1 || $port > 65535 || $repeats < 1) {
    fwrite(STDERR, "Invalid numeric options\n");
    exit(2);
}

if (Environment::requireQuiet(isset($options['require-quiet']), 'run-http-client.php')) {
    exit(2);
}

$baseDir = dirname(__DIR__);
$tlsFixture = null;
$tlsPort = $port + 1;
$serverArgs = ['--port=' . $port, '--mode=basic'];
$tlsServer = null;

if ($tls) {
    try {
        $tlsFixture = TlsFixture::generate();
    } catch (Throwable $e) {
        fwrite(STDERR, "TLS setup failed: {$e->getMessage()}\n");
        exit(1);
    }
}

$server = startServer($serverArgs, $baseDir);
$records = [];
$warnings = [];
$startedAt = date(DATE_ATOM);

try {
    waitForServer($server);
    if ($tls && $tlsFixture !== null) {
        $tlsServer = startServer([
            '--port=' . $tlsPort,
            '--mode=basic',
            '--tls-cert=' . $tlsFixture['cert'],
            '--tls-key=' . $tlsFixture['key'],
        ], $baseDir);
        waitForServer($tlsServer);
    }
    $httpUrl = 'http://127.0.0.1:' . $port . '/';
    $httpsUrl = 'https://127.0.0.1:' . $tlsPort . '/';
    $plainOptions = new HttpClientOptions();
    $h2cOptions = new HttpClientOptions(h2c: true);
    $caFile = $tlsFixture !== null ? $tlsFixture['cert'] : null;
    $tlsOptions = new HttpClientOptions(http2: false, allowSelfSigned: true, caFile: $caFile);
    $h2TlsOptions = new HttpClientOptions(http2: true, h2c: false, allowSelfSigned: true, caFile: $caFile);

    $scenarios = [
        ['benchmark' => 'http_client_sequential', 'concurrency' => 1, 'runner' => static fn (): array => runSequential($httpUrl, $requests, $warmup, false, $plainOptions, '')],
        ['benchmark' => 'http_client_blocking', 'concurrency' => 1, 'runner' => static fn (): array => runSequential($httpUrl, $requests, $warmup, true, $plainOptions, '')],
        ['benchmark' => 'http_client_concurrent', 'concurrency' => $concurrency, 'runner' => static fn (): array => runConcurrent($httpUrl, $requests, $concurrency, $warmup, $plainOptions, '')],
    ];

    if ($h2c) {
        $scenarios[] = ['benchmark' => 'http_client_h2c_sequential', 'concurrency' => 1, 'runner' => static fn (): array => runSequential($httpUrl, $requests, $warmup, false, $h2cOptions, '2.0')];
        $scenarios[] = ['benchmark' => 'http_client_h2c_concurrent', 'concurrency' => $concurrency, 'runner' => static fn (): array => runConcurrent($httpUrl, $requests, $concurrency, $warmup, $h2cOptions, '2.0')];
    }

    if ($tls) {
        $scenarios[] = ['benchmark' => 'http_client_tls_sequential', 'concurrency' => 1, 'runner' => static fn (): array => runSequential($httpsUrl, $requests, $warmup, false, $tlsOptions, '1.1')];
        $scenarios[] = ['benchmark' => 'http_client_tls_concurrent', 'concurrency' => $concurrency, 'runner' => static fn (): array => runConcurrent($httpsUrl, $requests, $concurrency, $warmup, $tlsOptions, '1.1')];
        $scenarios[] = ['benchmark' => 'http_client_h2_tls_sequential', 'concurrency' => 1, 'runner' => static fn (): array => runSequential($httpsUrl, $requests, $warmup, false, $h2TlsOptions, '2.0')];
        $scenarios[] = ['benchmark' => 'http_client_h2_tls_concurrent', 'concurrency' => $concurrency, 'runner' => static fn (): array => runConcurrent($httpsUrl, $requests, $concurrency, $warmup, $h2TlsOptions, '2.0')];
    }

    if ($competitors) {
        if (function_exists('curl_multi_init')) {
            $scenarios[] = ['benchmark' => 'http_client_curl_multi_concurrent', 'concurrency' => $concurrency, 'runtime' => 'curl-multi', 'runner' => static fn (): array => runCurlMulti($httpUrl, $requests, $concurrency, $warmup, false)];
            if ($tls) {
                $scenarios[] = ['benchmark' => 'http_client_curl_multi_tls_concurrent', 'concurrency' => $concurrency, 'runtime' => 'curl-multi', 'runner' => static fn (): array => runCurlMulti($httpsUrl, $requests, $concurrency, $warmup, true)];
            }
        }
        if (class_exists('React\\Http\\Browser')) {
            $scenarios[] = ['benchmark' => 'http_client_reactphp_concurrent', 'concurrency' => $concurrency, 'runtime' => 'reactphp/http-client', 'runner' => static fn (): array => runReactPhpClient($httpUrl, $requests, $concurrency, $warmup, false)];
        }
        if (extension_loaded('openswoole') && class_exists('OpenSwoole\\Coroutine\\Http\\Client')) {
            $scenarios[] = ['benchmark' => 'http_client_openswoole_concurrent', 'concurrency' => $concurrency, 'runtime' => 'openswoole/http-client', 'runner' => static fn (): array => runOpenSwooleClient($httpUrl, $requests, $concurrency, $warmup, false)];
        }
    }

    foreach ($scenarios as $scenario) {
        $benchmark = $scenario['benchmark'];
        $runtime = $scenario['runtime'] ?? 'renesans/http-client';
        echo $benchmark . " (requests={$requests}, concurrency={$scenario['concurrency']}, rounds={$repeats})\n";
        $roundResults = [];
        $roundExtra = [];

        for ($repeat = 0; $repeat < $repeats; $repeat++) {
            $outcome = $scenario['runner']();
            $result = $outcome['result'];

            if (($result['skipped'] ?? false) === true) {
                $roundResults = [];
                $roundExtra = $result;
                break;
            }

            $roundResults[] = $result;
            $roundExtra = $result;
        }

        if ($roundResults === []) {
            $record = [
                'benchmark' => $benchmark,
                'runtime' => $runtime,
                'requests' => $requests,
                'concurrency' => $scenario['concurrency'],
                'port' => $port,
            ] + $roundExtra;
            $records[] = $record;
            continue;
        }

        $result = HttpClientMetrics::aggregate($roundResults, $mode);
        $result['protocol'] = str_contains($benchmark, 'h2c') || str_contains($benchmark, 'h2_tls') ? '2.0' : '1.1';
        $result['transport'] = str_contains($benchmark, 'tls') ? 'tls' : (str_contains($benchmark, 'h2c') ? 'h2c' : 'plaintext');
        $result['warmup_requests'] = $warmup;
        $result['warmup_seconds'] = null;
        $result['benchmark'] = $benchmark;
        $result['runtime'] = $runtime;
        $result['requests'] = $requests;
        $result['concurrency'] = $scenario['concurrency'];
        $result['port'] = $port;
        $records[] = $result;

        if ($result['errors'] > 0) {
            $warnings[] = $benchmark . ": {$result['errors']} request errors";
        }

        printf(
            "  %-34s %10.1f req/s  rtt avg=%.3f ms p50=%.3f ms p99=%.3f ms errors=%d stdev=%.1f%%\n",
            $benchmark,
            $result['ops_per_sec'],
            $result['rtt_avg_ms'] ?? 0.0,
            $result['rtt_p50_ms'] ?? 0.0,
            $result['rtt_p99_ms'] ?? 0.0,
            $result['errors'],
            $result['stdev_percent'],
        );
    }
} finally {
    stopServer($server);
    if ($tlsServer !== null) {
        stopServer($tlsServer);
    }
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
        'h2c' => $h2c,
        'tls' => $tls,
        'competitors' => $competitors,
        'port' => $port,
        'tls_port' => $tls ? $tlsPort : null,
    ],
    'environment' => [
        'curl' => extension_loaded('curl'),
        'openssl' => extension_loaded('openssl'),
    ] + Environment::capture(),
    'records' => $records,
    'warnings' => $warnings,
];

$report = Report::finalize($report, $startedAt, $startTime, $quick, $mode, $loadStart);
$resultsDir = $baseDir . '/results';

try {
    $runFile = Report::save($resultsDir, 'http-client-latest.json', 'http-client', $report);
} catch (Throwable $e) {
    fwrite(STDERR, "cannot write report: {$e->getMessage()}\n");
    exit(1);
}

if (!empty($report['environment']['noisy'])) {
    echo 'WARN  noisy host: ' . ($report['environment']['noisy_reason'] ?? 'load_average/cpu_count above threshold') . "\n";
}

echo "Report saved to benchmarks/results/http-client-latest.json ({$runFile})\n";

exit($warnings === [] ? 0 : 1);
