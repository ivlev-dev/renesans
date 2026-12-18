<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\SocketClientFactory;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\BindContext;
use Amp\Socket\ResourceServerSocketFactory;
use Amp\Websocket\Server\Rfc6455Acceptor;
use Amp\Websocket\Server\Rfc6455ClientFactory;
use Amp\Websocket\Server\Websocket;
use Amp\Websocket\Server\WebsocketClientHandler;
use Amp\Websocket\WebsocketClient;
use Psr\Log\NullLogger;
use Renesans\Benchmarks\Result;
use function Amp\trapSignal;

$options = Result::parseOptions($argv);
$port = Result::intOption($options, 'port', 9201);

$logger = new NullLogger();
$errorHandler = new DefaultErrorHandler();
$server = new SocketHttpServer(
    $logger,
    new ResourceServerSocketFactory(),
    new SocketClientFactory($logger),
);

$server->expose('127.0.0.1:' . $port, (new BindContext())->withTcpNoDelay());

$clientHandler = new class() implements WebsocketClientHandler {
    public function handleClient(WebsocketClient $client, Request $request, Response $response): void
    {
        while ($message = $client->receive()) {
            $payload = $message->buffer();

            if ($message->isBinary()) {
                $client->sendBinary($payload);
            } else {
                $client->sendText($payload);
            }
        }
    }
};

$websocket = new Websocket(
    $server,
    $logger,
    new Rfc6455Acceptor(),
    $clientHandler,
    null,
    new Rfc6455ClientFactory(heartbeatQueue: null, rateLimit: null),
);

try {
    $server->start($websocket, $errorHandler);
} catch (Throwable $error) {
    fwrite(STDERR, 'Failed to listen on 127.0.0.1:' . $port . ': ' . $error->getMessage() . "\n");
    exit(1);
}

echo "READY\n";
fflush(STDOUT);

trapSignal([SIGINT, SIGTERM]);
$server->stop();
