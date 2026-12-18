<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Socket\SocketServer;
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

if ($mode === 'basic') {
    $handler = static fn (ServerRequestInterface $request): Response => new Response(
        200,
        ['Content-Type' => 'text/plain'],
        'OK',
    );
} else {
    $handler = static function (ServerRequestInterface $request) use ($json): Response {
        if ($request->getUri()->getPath() !== '/') {
            return new Response(404, ['Content-Type' => 'text/plain'], 'Not Found');
        }

        return new Response(
            200,
            ['Content-Type' => 'application/json', 'X-Middleware' => '1'],
            $json,
        );
    };
}

$server = new HttpServer($handler);

try {
    $socket = new SocketServer('127.0.0.1:' . $port, ['tcp' => ['tcp_nodelay' => true]]);
} catch (Throwable $error) {
    fwrite(STDERR, 'Failed to listen on 127.0.0.1:' . $port . ': ' . $error->getMessage() . "\n");
    exit(1);
}

$server->listen($socket);

$loop = Loop::get();
$loop->addSignal(SIGTERM, static function () use ($loop): void {
    $loop->stop();
});
$loop->addSignal(SIGINT, static function () use ($loop): void {
    $loop->stop();
});

echo "READY\n";
fflush(STDOUT);

$loop->run();
