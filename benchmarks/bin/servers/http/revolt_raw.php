<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Renesans\Benchmarks\HttpResponse;
use Renesans\Benchmarks\Result;

$options = Result::parseOptions($argv);
$port = Result::intOption($options, 'port', 9101);
$mode = Result::stringOption($options, 'mode', 'basic');

if ($mode !== 'basic' && $mode !== 'framework') {
    fwrite(STDERR, "Unknown --mode={$mode}, expected basic or framework\n");
    exit(2);
}

$json = json_encode(['status' => 'ok', 'service' => 'renesans'], JSON_UNESCAPED_SLASHES);
if (!is_string($json)) {
    fwrite(STDERR, "failed to encode benchmark payload\n");
    exit(2);
}

$basic = HttpResponse::RAW;
$framework = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nX-Middleware: 1\r\nContent-Length: "
    . strlen($json) . "\r\nConnection: keep-alive\r\n\r\n" . $json;
$notFound = "HTTP/1.1 404 Not Found\r\nContent-Type: text/plain\r\nContent-Length: 9\r\nConnection: keep-alive\r\n\r\nNot Found";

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

/**
 * Only the request line matters here, so the path is taken from the first line of the head.
 */
$pathOf = static function (string $head): string {
    $line = $head === '' ? '' : explode("\r\n", $head, 2)[0];
    $parts = explode(' ', $line);
    $target = $parts[1] ?? '/';
    $query = strpos($target, '?');

    return $query === false ? $target : substr($target, 0, $query);
};

/**
 * One response per completed request head; the body is chosen by mode and request path.
 */
$respond = static function (int $key, string $head) use (&$clients, &$flushPending, $closeClient, $mode, $basic, $framework, $notFound, $pathOf): void {
    if (!isset($clients[$key])) {
        return;
    }
    if ($mode === 'basic') {
        $response = $basic;
    } else {
        $response = $pathOf($head) === '/' ? $framework : $notFound;
    }
    if ($clients[$key]['pending'] !== '') {
        $clients[$key]['pending'] .= $response;
        return;
    }
    $written = @fwrite($clients[$key]['stream'], $response);
    if ($written === strlen($response)) {
        return;
    }
    if ($written === false) {
        $closeClient($key);
        return;
    }
    $clients[$key]['pending'] = substr($response, $written);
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
                $head = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 4);
                $respond($key, $head);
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
