<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Renesans\Benchmarks\Result;
use Workerman\Connection\TcpConnection;
use Workerman\Events\Fiber;
use Workerman\Worker;

$options = Result::parseOptions($argv);
$port = Result::intOption($options, 'port', 9201);

$argv = [$argv[0] ?? 'workerman.php', 'start'];
$_SERVER['argv'] = $argv;
$argc = 2;

Worker::$daemonize = false;
Worker::$pidFile = sys_get_temp_dir() . '/renesans-bench-ws-workerman-' . getmypid() . '.pid';
Worker::$logFile = '/tmp/renesans-bench-ws-workerman.log';
if (class_exists(Fiber::class)) {
    Worker::$eventLoopClass = Fiber::class;
}

$worker = new Worker("websocket://127.0.0.1:{$port}");
$worker->count = 1;
$worker->reusePort = false;

$worker->onWorkerStart = static function (): void {
    echo "READY\n";
    fflush(STDOUT);
};

$worker->onMessage = static function (TcpConnection $connection, string $data): void {
    if ($data !== '') {
        $connection->send($data);
    }
};

try {
    Worker::runAll();
} catch (Throwable $error) {
    fwrite(STDERR, 'Workerman WebSocket server failed: ' . $error->getMessage() . "\n");
    exit(1);
}
