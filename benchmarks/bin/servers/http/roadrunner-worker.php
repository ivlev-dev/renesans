<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Worker;

$mode = getenv('BENCH_MODE') ?: 'basic';
if ($mode !== 'basic' && $mode !== 'framework') {
    $mode = 'basic';
}

$json = json_encode(['status' => 'ok', 'service' => 'renesans'], JSON_UNESCAPED_SLASHES);
if (!is_string($json)) {
    $json = '{"status":"ok","service":"renesans"}';
}

$worker = Worker::create();
$factory = new Psr17Factory();
$psr7 = new PSR7Worker($worker, $factory, $factory, $factory);

while (true) {
    try {
        $request = $psr7->waitRequest();
    } catch (Throwable $error) {
        $psr7->respond(new Response(400, ['Content-Type' => 'text/plain'], 'Bad Request'));
        continue;
    }

    if ($request === null) {
        break;
    }

    try {
        if ($mode === 'basic') {
            $psr7->respond(new Response(200, ['Content-Type' => 'text/plain'], 'OK'));
            continue;
        }

        if ($request->getUri()->getPath() !== '/') {
            $psr7->respond(new Response(404, ['Content-Type' => 'text/plain'], 'Not Found'));
            continue;
        }

        $psr7->respond(new Response(
            200,
            ['Content-Type' => 'application/json', 'X-Middleware' => '1'],
            $json,
        ));
    } catch (Throwable $error) {
        $psr7->respond(new Response(500, ['Content-Type' => 'text/plain'], 'Internal Server Error'));
        $worker->error($error->getMessage());
    }
}
