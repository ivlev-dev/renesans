<?php

declare(strict_types=1);

require __DIR__ . '/../../../../vendor/autoload.php';

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Coroutine\Coroutine;
use Renesans\EventLoop\EventLoop;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use Renesans\Application\Runtime\HttpServerWorker;
use Renesans\Server\ServerOptions;

use function Renesans\Coroutine\delay;

$address = $argv[1] ?? '127.0.0.1:8080';
$marker = getenv('TEST_SHUTDOWN_MARKER');

if (is_string($marker) && $marker !== '') {
    register_shutdown_function(static function () use ($marker): void {
        file_put_contents($marker, (string) getmypid());
    });
}

$loop = new EventLoop();
$server = new HttpServer($address, new ServerOptions(reusePort: true), $loop);
$server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
    $path = $request->getUri()->getPath();

    if ($path === '/slow') {
        delay(0.25);
    }

    return new Response(
        200,
        ['Content-Type' => 'text/plain'],
        (string) json_encode([
            'pid' => getmypid(),
            'worker' => getenv('RENESANS_WORKER_ID'),
            'generation' => getenv('RENESANS_WORKER_GENERATION'),
            'path' => $path,
        ]),
    );
});

$graceful = getenv('TEST_GRACEFUL_TIMEOUT');
$worker = new HttpServerWorker($server, $loop, is_string($graceful) ? (float) $graceful : 5.0);
$worker->start();
$readyFile = getenv('RENESANS_READY_FILE');

if (is_string($readyFile) && $readyFile !== '') {
    file_put_contents($readyFile, 'READY');
}

$worker->run();
