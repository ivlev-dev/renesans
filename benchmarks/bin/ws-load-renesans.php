<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/vendor/autoload.php';

use Renesans\Benchmarks\Result;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\Loop;
use Renesans\WebSocket\WebSocketClient;
use Renesans\WebSocket\WebSocketConnection;
use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;

$options = Result::parseOptions($argv);
$port = Result::intOption($options, 'port', 9201);
$server = Result::stringOption($options, 'server', 'unknown');
$clients = Result::intOption($options, 'clients', 20);
$messages = Result::intOption($options, 'messages', 100);
$warmup = Result::intOption($options, 'warmup', 3);
$duration = (float) Result::stringOption($options, 'duration', '0');
$recvTimeout = (float) Result::stringOption($options, 'recv-timeout', '5.0');
$payload = str_repeat('x', 64);

if ($clients === 0 || ($messages === 0 && $duration <= 0.0)) {
    echo json_encode(['benchmark' => 'ws_echo', 'runtime' => $server, 'client' => 'renesans', 'ops' => 0, 'ops_per_sec' => 0.0], JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
}

$loop = Loop::get();
$summary = null;

$runner = async(static function () use ($port, $server, $clients, $messages, $duration, $warmup, $recvTimeout, $payload, &$summary): void {
    $connectFutures = [];

    for ($i = 0; $i < $clients; $i++) {
        $connectFutures[] = async(static function () use ($port, $warmup, $recvTimeout, $payload): WebSocketConnection|string {
            try {
                $connection = WebSocketClient::connect('ws://127.0.0.1:' . $port . '/', [], null, 5.0);

                for ($w = 0; $w < $warmup; $w++) {
                    $connection->sendText($payload);
                    $message = $connection->receive($recvTimeout);

                    if ($message === null || $message->payload !== $payload) {
                        $connection->close();

                        return 'warmup echo mismatch';
                    }
                }

                return $connection;
            } catch (Throwable $error) {
                return $error->getMessage();
            }
        });
    }

    $connected = await(Future::all($connectFutures));
    $connections = [];
    $errors = 0;

    foreach ($connected as $item) {
        if ($item instanceof WebSocketConnection) {
            $connections[] = $item;
        } else {
            $errors++;
        }
    }

    if ($connections === []) {
        $summary = ['skipped' => true, 'reason' => 'no connections: ' . (string) (reset($connected) ?: 'unknown')];

        return;
    }

    $start = hrtime(true);
    $timedFutures = [];

    foreach ($connections as $connection) {
        $timedFutures[] = async(static function () use ($connection, $messages, $duration, $recvTimeout, $payload): array {
            $rtts = [];
            $completed = 0;
            $localErrors = 0;

            try {
                $deadline = $duration > 0.0 ? hrtime(true) + (int) ($duration * 1_000_000_000) : null;

                for ($m = 0; ($deadline !== null && hrtime(true) < $deadline) || ($deadline === null && $m < $messages); $m++) {
                    $t0 = hrtime(true);
                    $connection->sendText($payload);
                    $message = $connection->receive($recvTimeout);

                    if ($message === null || $message->payload !== $payload) {
                        $localErrors++;
                        break;
                    }

                    $rtts[] = (hrtime(true) - $t0) / 1e6;
                    $completed++;
                }
            } catch (Throwable) {
                $localErrors++;
            } finally {
                try {
                    $connection->close();
                } catch (Throwable) {
                }
            }

            return ['rtts' => $rtts, 'completed' => $completed, 'errors' => $localErrors];
        });
    }

    $timed = await(Future::all($timedFutures));
    $seconds = (hrtime(true) - $start) / 1e9;

    $allRtts = [];
    $completed = 0;

    foreach ($timed as $item) {
        $completed += $item['completed'];
        $errors += $item['errors'];
        foreach ($item['rtts'] as $rtt) {
            $allRtts[] = $rtt;
        }
    }

    if ($completed === 0) {
        $summary = ['skipped' => true, 'reason' => "no messages completed (errors: {$errors})"];

        return;
    }

    sort($allRtts, SORT_NUMERIC);
    $count = count($allRtts);
    $avg = $count > 0 ? array_sum($allRtts) / $count : 0.0;
    $p50 = $count > 0 ? $allRtts[(int) floor(($count - 1) * 0.50)] : 0.0;
    $p99 = $count > 0 ? $allRtts[(int) floor(($count - 1) * 0.99)] : 0.0;
    $expected = $duration > 0.0 ? null : $clients * $messages;

    $summary = [
        'benchmark' => 'ws_echo',
        'runtime' => $server,
        'client' => 'renesans',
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
});

Loop::run();

$summary ??= ['skipped' => true, 'reason' => 'benchmark did not finish'];

if (($summary['skipped'] ?? false) === true) {
    Result::skipped('ws_echo', $server, (string) ($summary['reason'] ?? 'failed'));
    exit(0);
}

echo json_encode($summary, JSON_UNESCAPED_SLASHES) . PHP_EOL;
