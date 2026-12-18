<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use React\EventLoop\Loop;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;
use Renesans\Benchmarks\HttpResponse;

$port = HttpResponse::port($argv);

try {
    $server = new SocketServer('127.0.0.1:' . $port, ['tcp' => ['tcp_nodelay' => true]]);
} catch (Throwable $error) {
    fwrite(STDERR, "Failed to listen on 127.0.0.1:{$port}: " . $error->getMessage() . "\n");
    exit(1);
}

$server->on('connection', static function (ConnectionInterface $connection): void {
    $buffer = '';

    $connection->on('data', static function (string $chunk) use (&$buffer, $connection): void {
        $buffer .= $chunk;

        while (($pos = strpos($buffer, "\r\n\r\n")) !== false) {
            $buffer = substr($buffer, $pos + 4);
            $connection->write(HttpResponse::RAW);
        }
    });

    $connection->on('close', static function () use (&$buffer): void {
        $buffer = '';
    });

    $connection->on('error', static function () use ($connection): void {
        $connection->close();
    });
});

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
