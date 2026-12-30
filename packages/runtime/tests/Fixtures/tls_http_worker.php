<?php

declare(strict_types=1);

require __DIR__ . '/../../../../vendor/autoload.php';

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\EventLoop\EventLoop;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use Renesans\Application\Runtime\HttpServerWorker;
use Renesans\Server\ServerOptions;
use Renesans\Server\TlsOptions;

$address = $argv[1] ?? '127.0.0.1:8443';
$cert = $argv[2] ?? '';
$key = $argv[3] ?? '';

$loop = new EventLoop();
$server = new HttpServer(
    $address,
    new ServerOptions(
        reusePort: true,
        tls: new TlsOptions(localCert: $cert, localKey: $key, alpnProtocols: ['http/1.1']),
    ),
    $loop,
);
$server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
    return new Response(
        200,
        ['Content-Type' => 'text/plain'],
        (string) json_encode([
            'pid' => getmypid(),
            'path' => $request->getUri()->getPath(),
        ]),
    );
});

$worker = new HttpServerWorker($server, $loop, 5.0);
$worker->start();
$readyFile = getenv('RENESANS_READY_FILE');

if (is_string($readyFile) && $readyFile !== '') {
    file_put_contents($readyFile, 'READY');
}

$worker->run();
