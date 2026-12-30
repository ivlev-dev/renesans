<?php

declare(strict_types=1);

use Renesans\Benchmarks\HttpResponse;
use Renesans\Benchmarks\Result;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = Result::parseOptions($argv);
$port = Result::intOption($options, 'port', 9001);
$requests = Result::intOption($options, 'requests', 10_000);
$runtime = Result::stringOption($options, 'runtime', 'unknown');

if ($requests === 0) {
    Result::emit('pingpong', $runtime, 0, 0.0, ['note' => 'nothing sent']);
    exit(0);
}

$client = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 5);
if ($client === false) {
    fwrite(STDERR, "Failed to connect to 127.0.0.1:{$port}: {$errstr} ({$errno})\n");
    exit(1);
}
stream_set_blocking($client, true);
stream_set_timeout($client, 10);

$request = "GET / HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: keep-alive\r\n\r\n";
$requestLength = strlen($request);
$responseLength = strlen(HttpResponse::RAW);
$deadline = microtime(true) + max(30.0, $requests * 0.1);

$rtts = [];
$start = hrtime(true);
for ($i = 0; $i < $requests; $i++) {
    $requestStarted = hrtime(true);
    if (@fwrite($client, $request) !== $requestLength) {
        fwrite(STDERR, "Write failed at request {$i}\n");
        exit(1);
    }

    $response = '';
    $received = 0;
    while ($received < $responseLength) {
        $chunk = @fread($client, $responseLength - $received);
        if ($chunk === '' || $chunk === false) {
            if (feof($client)) {
                fwrite(STDERR, "Connection closed at request {$i} after {$received} bytes\n");
                exit(1);
            }
            if (stream_get_meta_data($client)['timed_out'] ?? false) {
                fwrite(STDERR, "Read timeout at request {$i} after {$received} bytes\n");
                exit(1);
            }
            if (microtime(true) > $deadline) {
                fwrite(STDERR, "Deadline exceeded at request {$i} after {$received} bytes\n");
                exit(1);
            }
            continue;
        }
        $response .= $chunk;
        $received += strlen($chunk);
    }

    if ($response !== HttpResponse::RAW) {
        fwrite(STDERR, "Unexpected response at request {$i}: " . addcslashes($response, "\r\n") . "\n");
        exit(1);
    }
    $rtts[] = (hrtime(true) - $requestStarted) / 1e6;
}
$seconds = (hrtime(true) - $start) / 1e9;
fclose($client);

$latency = \Renesans\Benchmarks\BenchmarkRunner::latencySummary($rtts);

Result::emit('pingpong', $runtime, $requests, $seconds, [
    'rtt_ms' => round($seconds * 1000 / $requests, 4),
    'rtt_avg_ms' => $latency['rtt_avg_ms'],
    'rtt_p50_ms' => $latency['rtt_p50_ms'],
    'rtt_p99_ms' => $latency['rtt_p99_ms'],
    'attempts' => $requests,
    'successful' => $requests,
    'errors' => 0,
    'note' => 'sequential request/response on one keep-alive connection',
]);
