<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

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

$server = new OpenSwoole\Http\Server('127.0.0.1', $port, SWOOLE_BASE, OpenSwoole\Constant::SOCK_TCP);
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

$server->on('request', static function (OpenSwoole\Http\Request $request, OpenSwoole\Http\Response $response) use ($mode, $json): void {
    if ($mode === 'basic') {
        $response->header('Content-Type', 'text/plain');
        $response->end('OK');

        return;
    }

    $path = (string) ($request->server['request_uri'] ?? '/');
    if ($path !== '/') {
        $response->status(404);
        $response->header('Content-Type', 'text/plain');
        $response->end('Not Found');

        return;
    }

    $response->status(200);
    $response->header('Content-Type', 'application/json');
    $response->header('X-Middleware', '1');
    $response->end($json);
});

if (!$server->start()) {
    fwrite(STDERR, "OpenSwoole HTTP server failed to start on 127.0.0.1:{$port}\n");
    exit(1);
}
