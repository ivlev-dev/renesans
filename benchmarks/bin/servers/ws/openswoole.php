<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Renesans\Benchmarks\Result;

$options = Result::parseOptions($argv);
$port = Result::intOption($options, 'port', 9201);

$server = new OpenSwoole\WebSocket\Server('127.0.0.1', $port, SWOOLE_BASE, OpenSwoole\Constant::SOCK_TCP);
$server->set([
    'worker_num' => 1,
    'reactor_num' => 1,
    'open_http2_protocol' => false,
    'open_tcp_nodelay' => true,
    'log_level' => OpenSwoole\Constant::LOG_ERROR,
]);

$server->on('start', static function (): void {
    echo "READY\n";
    fflush(STDOUT);
});

$server->on('message', static function (OpenSwoole\WebSocket\Server $server, OpenSwoole\WebSocket\Frame $frame): void {
    $opcode = $frame->opcode === WEBSOCKET_OPCODE_BINARY ? WEBSOCKET_OPCODE_BINARY : WEBSOCKET_OPCODE_TEXT;
    $server->push($frame->fd, $frame->data, $opcode);
});

if (!$server->start()) {
    fwrite(STDERR, "OpenSwoole WebSocket server failed to start on 127.0.0.1:{$port}\n");
    exit(1);
}
