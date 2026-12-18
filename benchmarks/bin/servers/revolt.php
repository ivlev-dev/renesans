<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Renesans\Benchmarks\HttpResponse;

$port = HttpResponse::port($argv);
$server = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "Failed to bind 127.0.0.1:{$port}: {$errstr} ({$errno})\n");
    exit(1);
}
stream_set_blocking($server, false);

/**
 * state per connection: inbound partial request, outbound partial response, watcher ids.
 *
 * @var array<int, array{stream: resource, buffer: string, pending: string, read: ?string, write: ?string}> $clients
 */
$clients = [];

$closeClient = static function (int $key) use (&$clients): void {
    $client = $clients[$key]['stream'] ?? null;
    $read = $clients[$key]['read'] ?? null;
    $write = $clients[$key]['write'] ?? null;
    unset($clients[$key]);
    if (is_string($write)) {
        Revolt\EventLoop::cancel($write);
    }
    if (is_string($read)) {
        Revolt\EventLoop::cancel($read);
    }
    if (is_resource($client)) {
        @fclose($client);
    }
};

$flushPending = null;
$flushPending = static function (int $key) use (&$clients, &$flushPending, $closeClient): void {
    if (!isset($clients[$key])) {
        return;
    }
    $client = $clients[$key]['stream'];
    $pending = $clients[$key]['pending'];
    $written = @fwrite($client, $pending);
    if ($written === false || ($written === 0 && feof($client))) {
        $closeClient($key);
        return;
    }
    if ($written === strlen($pending)) {
        $clients[$key]['pending'] = '';
        $write = $clients[$key]['write'];
        $clients[$key]['write'] = null;
        if (is_string($write)) {
            Revolt\EventLoop::cancel($write);
        }
        return;
    }
    $clients[$key]['pending'] = substr($pending, $written);
    if ($clients[$key]['write'] === null) {
        $clients[$key]['write'] = Revolt\EventLoop::onWritable($client, static function () use (&$flushPending, $key): void {
            $flushPending($key);
        });
    }
};

$respond = static function (int $key) use (&$clients, &$flushPending, $closeClient): void {
    if (!isset($clients[$key])) {
        return;
    }
    if ($clients[$key]['pending'] !== '') {
        $clients[$key]['pending'] .= HttpResponse::RAW;
        return;
    }
    $written = @fwrite($clients[$key]['stream'], HttpResponse::RAW);
    if ($written === strlen(HttpResponse::RAW)) {
        return;
    }
    if ($written === false) {
        $closeClient($key);
        return;
    }
    $clients[$key]['pending'] = substr(HttpResponse::RAW, $written);
    $flushPending($key);
};

Revolt\EventLoop::onReadable($server, static function () use ($server, &$clients, $closeClient, $respond): void {
    while ($client = @stream_socket_accept($server, 0)) {
        stream_set_blocking($client, false);
        $key = (int) $client;
        if (isset($clients[$key])) {
            $closeClient($key);
        }
        $clients[$key] = ['stream' => $client, 'buffer' => '', 'pending' => '', 'read' => null, 'write' => null];
        $clients[$key]['read'] = Revolt\EventLoop::onReadable($client, static function () use ($client, &$clients, $key, $closeClient, $respond): void {
            $data = @fread($client, 65536);
            if ($data === '' || $data === false) {
                if (feof($client)) {
                    $closeClient($key);
                }
                return;
            }
            $buffer = $clients[$key]['buffer'] . $data;
            while (($pos = strpos($buffer, "\r\n\r\n")) !== false) {
                $buffer = substr($buffer, $pos + 4);
                $respond($key);
                if (!isset($clients[$key])) {
                    return;
                }
            }
            $clients[$key]['buffer'] = $buffer;
        });
    }
});

echo "READY\n";
fflush(STDOUT);

Revolt\EventLoop::run();
