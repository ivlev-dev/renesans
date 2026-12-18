<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__, 4) . '/vendor/autoload.php';

use Renesans\Benchmarks\Result;
use Renesans\EventLoop\Loop;
use Renesans\Http\HttpServer;
use Renesans\WebSocket\Opcode;
use Renesans\WebSocket\WebSocketConnection;
use Renesans\WebSocket\WebSocketServer;

$options = Result::parseOptions($argv);
$port = Result::intOption($options, 'port', 9201);

$http = new HttpServer('127.0.0.1:' . $port);
$ws = new WebSocketServer();
$ws->attach($http);
$ws->onConnection(static function (WebSocketConnection $connection): void {
    try {
        while (true) {
            $message = $connection->receive();
            if ($message === null) {
                break;
            }
            if ($message->opcode === Opcode::Text) {
                $connection->sendText($message->payload);
            } else {
                $connection->sendBinary($message->payload);
            }
        }
    } catch (Throwable) {
    }
});

try {
    $http->start();
} catch (Throwable $error) {
    fwrite(STDERR, 'Failed to listen on 127.0.0.1:' . $port . ': ' . $error->getMessage() . "\n");
    exit(1);
}

echo "READY\n";
fflush(STDOUT);

Loop::run();
