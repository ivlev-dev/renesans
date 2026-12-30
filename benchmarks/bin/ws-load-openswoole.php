<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Renesans\Benchmarks\Result;

$options = Result::parseOptions($argv);
$port = Result::intOption($options, 'port', 9201);
$server = Result::stringOption($options, 'server', 'unknown');
$clients = Result::intOption($options, 'clients', 20);
$messages = Result::intOption($options, 'messages', 100);
$warmup = Result::intOption($options, 'warmup', 3);
$duration = (float) Result::stringOption($options, 'duration', '0');
$recvTimeout = (float) Result::stringOption($options, 'recv-timeout', '5.0');
$payload = str_repeat('x', 64);

if (!extension_loaded('openswoole') || !class_exists('OpenSwoole\\Coroutine\\Http\\Client')) {
    Result::skipped('ws_echo', $server, 'openswoole coroutine client is not available');
    exit(0);
}

if ($clients === 0 || ($messages === 0 && $duration <= 0.0)) {
    echo json_encode(['benchmark' => 'ws_echo', 'runtime' => $server, 'client' => 'openswoole', 'ops' => 0, 'ops_per_sec' => 0.0], JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
}

$scheduler = new OpenSwoole\Coroutine\Scheduler();
$ready = new OpenSwoole\Coroutine\Channel($clients * 2 + 1);
$gate = new OpenSwoole\Coroutine\Channel($clients * 2 + 1);
$results = new OpenSwoole\Coroutine\Channel($clients * 2 + 1);

for ($i = 0; $i < $clients; $i++) {
    $scheduler->add(static function () use ($port, $messages, $warmup, $duration, $recvTimeout, $ready, $gate, $results, $payload): void {
        $client = null;
        $rtts = [];
        $completed = 0;
        $errors = 0;
        $signaled = false;

        try {
            $client = new OpenSwoole\Coroutine\Http\Client('127.0.0.1', $port);
            $client->set(['websocket_mask' => true, 'timeout' => $recvTimeout]);

            if (!$client->upgrade('/')) {
                throw new RuntimeException('upgrade failed: ' . (string) $client->errMsg);
            }

            for ($w = 0; $w < $warmup; $w++) {
                if (!$client->push($payload)) {
                    throw new RuntimeException('warmup push failed');
                }

                $frame = $client->recv($recvTimeout);

                if (!$frame instanceof OpenSwoole\WebSocket\Frame || $frame->data !== $payload) {
                    throw new RuntimeException('warmup echo mismatch');
                }
            }

            $ready->push(true, 5.0);
            $signaled = true;
            $gate->pop(20.0);

            $deadline = $duration > 0.0 ? hrtime(true) + (int) ($duration * 1_000_000_000) : null;

            for ($m = 0; ($deadline !== null && hrtime(true) < $deadline) || ($deadline === null && $m < $messages); $m++) {
                $t0 = hrtime(true);

                if (!$client->push($payload)) {
                    $errors++;
                    break;
                }

                $frame = $client->recv($recvTimeout);

                if (!$frame instanceof OpenSwoole\WebSocket\Frame || $frame->data !== $payload) {
                    $errors++;
                    break;
                }

                $rtts[] = (hrtime(true) - $t0) / 1e6;
                $completed++;
            }
        } catch (Throwable $error) {
            $errors++;
            if (!$signaled) {
                $ready->push(false, 5.0);
                $signaled = true;
            }
        } finally {
            if ($client !== null) {
                $client->close();
            }

            $results->push(['rtts' => $rtts, 'completed' => $completed, 'errors' => $errors], 10.0);
        }
    });
}

$summary = null;

$scheduler->add(static function () use ($clients, $messages, $duration, $ready, $gate, $results, $server, &$summary): void {
    $readyCount = 0;
    $failed = 0;

    for ($i = 0; $i < $clients; $i++) {
        $signal = $ready->pop(20.0);
        if ($signal === true) {
            $readyCount++;
        } else {
            $failed++;
        }
    }

    $start = hrtime(true);

    for ($i = 0; $i < $readyCount; $i++) {
        $gate->push(true, 10.0);
    }

    $allRtts = [];
    $completed = 0;
    $errors = $failed;

    for ($i = 0; $i < $clients; $i++) {
        $item = $results->pop(60.0);
        if (!is_array($item)) {
            $errors++;
            continue;
        }

        $completed += $item['completed'];
        $errors += $item['errors'];
        foreach ($item['rtts'] as $rtt) {
            $allRtts[] = $rtt;
        }
    }

    $seconds = (hrtime(true) - $start) / 1e9;
    $expected = $duration > 0.0 ? null : $clients * $messages;

    if ($completed === 0) {
        $summary = ['skipped' => true, 'reason' => "no messages completed (errors: {$errors})"];
    } else {
        sort($allRtts, SORT_NUMERIC);
        $count = count($allRtts);
        $avg = $count > 0 ? array_sum($allRtts) / $count : 0.0;
        $p50 = $count > 0 ? $allRtts[(int) floor(($count - 1) * 0.50)] : 0.0;
        $p99 = $count > 0 ? $allRtts[(int) floor(($count - 1) * 0.99)] : 0.0;

        $summary = [
            'benchmark' => 'ws_echo',
            'runtime' => $server,
            'client' => 'openswoole',
            'clients' => $clients,
            'messages_per_client' => $duration > 0.0 ? null : $messages,
            'duration_seconds' => $duration,
            'total_messages' => $completed,
            'expected_messages' => $expected,
            'completed' => $completed,
            'errors' => $errors,
            'seconds' => round($seconds, 6),
            'ops' => $completed,
            'ops_per_sec' => round($completed / max($seconds, 1e-9), 2),
            'messages_per_sec' => round($completed / max($seconds, 1e-9), 2),
            'rtt_avg_ms' => round($avg, 4),
            'rtt_p50_ms' => round($p50, 4),
            'rtt_p99_ms' => round($p99, 4),
        ];
    }
});

$scheduler->start();

$summary ??= ['skipped' => true, 'reason' => 'coordinator did not finish'];

if (($summary['skipped'] ?? false) === true) {
    Result::skipped('ws_echo', $server, (string) ($summary['reason'] ?? 'failed'));
    exit(0);
}

echo json_encode($summary, JSON_UNESCAPED_SLASHES) . PHP_EOL;
