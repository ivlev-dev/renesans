<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Renesans\Benchmarks\Result;
use Workerman\Connection\TcpConnection;
use Workerman\Events\Fiber;
use Workerman\Protocols\Http\Request;
use Workerman\Protocols\Http\Response;
use Workerman\Worker;

$options = Result::parseOptions($argv);
$port = Result::intOption($options, 'port', 9101);
$mode = Result::stringOption($options, 'mode', 'basic');
$loop = Result::stringOption($options, 'loop', 'fiber');

if ($mode !== 'basic' && $mode !== 'framework') {
    fwrite(STDERR, "Unknown --mode={$mode}, expected basic or framework\n");
    exit(2);
}

$json = json_encode(['status' => 'ok', 'service' => 'renesans'], JSON_UNESCAPED_SLASHES);
if (!is_string($json)) {
    fwrite(STDERR, "failed to encode benchmark payload\n");
    exit(2);
}

$argv = [$argv[0] ?? 'workerman.php', 'start'];
$_SERVER['argv'] = $argv;
$argc = 2;

Worker::$daemonize = false;
Worker::$pidFile = sys_get_temp_dir() . '/renesans-bench-http-workerman-' . getmypid() . '.pid';
Worker::$logFile = '/tmp/renesans-bench-http-workerman.log';
if ($loop === 'fiber' && class_exists(Fiber::class)) {
    Worker::$eventLoopClass = Fiber::class;
}

$worker = new Worker("http://127.0.0.1:{$port}");
$worker->count = 1;
$worker->reusePort = false;

$worker->onWorkerStart = static function (): void {
    echo "READY\n";
    fflush(STDOUT);
};

$worker->onMessage = static function (TcpConnection $connection, Request $request) use ($mode, $json): void {
    if ($mode === 'basic') {
        $connection->send(new Response(200, ['Content-Type' => 'text/plain'], 'OK'));

        return;
    }

    if ($request->path() !== '/') {
        $connection->send(new Response(404, ['Content-Type' => 'text/plain'], 'Not Found'));

        return;
    }

    $connection->send(new Response(200, ['Content-Type' => 'application/json', 'X-Middleware' => '1'], $json));
};

try {
    Worker::runAll();
} catch (Throwable $error) {
    fwrite(STDERR, 'Workerman HTTP server failed: ' . $error->getMessage() . "\n");
    exit(1);
}
