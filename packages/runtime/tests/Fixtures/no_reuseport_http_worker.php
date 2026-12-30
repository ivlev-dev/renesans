<?php

declare(strict_types=1);

require __DIR__ . '/../../../../vendor/autoload.php';

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Application\Runtime\HttpServerWorker;
use Renesans\EventLoop\EventLoop;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use Renesans\Server\ServerOptions;

$address = $argv[1] ?? '127.0.0.1:0';
$loop = new EventLoop();
$server = new HttpServer($address, new ServerOptions(reusePort: false), $loop);
$server->setHandler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
    200,
    ['Content-Type' => 'text/plain'],
    (string) json_encode(['pid' => getmypid(), 'path' => $request->getUri()->getPath()]),
));
$worker = new HttpServerWorker($server, $loop, 5.0);
$worker->start();
$readyFile = getenv('RENESANS_READY_FILE');

if (is_string($readyFile) && $readyFile !== '') {
    file_put_contents($readyFile, 'READY');
}

$worker->run();
