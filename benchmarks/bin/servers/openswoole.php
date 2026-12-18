<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Renesans\Benchmarks\HttpResponse;

$port = HttpResponse::port($argv);

$mode = defined('SWOOLE_BASE') ? SWOOLE_BASE : 1;
$server = new OpenSwoole\Server('127.0.0.1', $port, $mode);
$server->set([
    'worker_num' => 1,
    'reactor_num' => 1,
    'enable_coroutine' => false,
    'log_level' => OpenSwoole\Constant::LOG_ERROR,
    'open_http_protocol' => false,
    'open_http2_protocol' => false,
    'open_tcp_nodelay' => true,
]);

/**
 * Raw TCP mode hands out read chunks, so several requests in one chunk have to be counted and
 * a request split over two chunks must not be answered before it is complete.
 *
 * @var array<int, string> $buffers
 */
$buffers = [];

$server->on('workerStart', static function () use (&$buffers): void {
    $buffers = [];
    echo "READY\n";
    fflush(STDOUT);
});

$server->on('receive', static function (OpenSwoole\Server $server, int $fd, int $reactorId, string $data) use (&$buffers): void {
    $buffer = ($buffers[$fd] ?? '') . $data;
    while (($pos = strpos($buffer, "\r\n\r\n")) !== false) {
        $buffer = substr($buffer, $pos + 4);
        $server->send($fd, HttpResponse::RAW);
    }
    if ($buffer === '') {
        unset($buffers[$fd]);
        return;
    }
    $buffers[$fd] = $buffer;
});

$server->on('close', static function (OpenSwoole\Server $server, int $fd) use (&$buffers): void {
    unset($buffers[$fd]);
});

if (!$server->start()) {
    fwrite(STDERR, "OpenSwoole server failed to start on 127.0.0.1:{$port}\n");
    exit(1);
}
