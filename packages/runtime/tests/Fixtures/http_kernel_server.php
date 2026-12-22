<?php

declare(strict_types=1);

require __DIR__ . '/../../../../vendor/autoload.php';

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Application\Application;
use Renesans\Application\HttpKernel;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Http\Message\Response;

use function Renesans\Coroutine\delay;

$address = $argv[1] ?? '127.0.0.1:0';
$marker = $argv[2] ?? '';

$app = new Application(
    __DIR__,
    new Config([
        'http' => [
            'address' => $address,
            'shutdown_timeout' => 2.0,
            'handler' => static function (ServerRequestInterface $request): ResponseInterface {
                if ($request->getUri()->getPath() === '/slow') {
                    delay(0.2);
                }

                return new Response(200, ['Content-Type' => 'text/plain'], 'kernel:' . $request->getUri()->getPath());
            },
        ],
    ]),
    new Env(),
);

$app->onShutdown(static function () use ($marker): void {
    if ($marker !== '') {
        file_put_contents($marker, 'shutdown');
    }
});

$kernel = new HttpKernel($app);
$kernel->run();
