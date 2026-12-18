<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Renesans\Benchmarks\HttpResponse;
use Workerman\Connection\TcpConnection;
use Workerman\Events\Fiber;
use Workerman\Worker;

$port = HttpResponse::port($argv);

$argv = [$argv[0] ?? 'workerman.php', 'start'];
$_SERVER['argv'] = $argv;
$argc = 2;

Worker::$daemonize = false;
Worker::$pidFile = sys_get_temp_dir() . '/renesans-bench-workerman-' . getmypid() . '.pid';
Worker::$logFile = '/tmp/renesans-bench-workerman.log';
Worker::$eventLoopClass = Fiber::class;

$worker = new Worker("tcp://127.0.0.1:{$port}");
$worker->count = 1;
$worker->reusePort = false;

/**
 * A tcp:// worker hands out raw read chunks, so several requests in one chunk have to be
 * counted and a request split over two chunks must not be answered before it is complete.
 *
 * @var array<int, string> $buffers
 */
$buffers = [];

$worker->onWorkerStart = static function (): void {
    echo "READY\n";
    fflush(STDOUT);
};

$worker->onMessage = static function (TcpConnection $connection, mixed $data) use (&$buffers): void {
    if (!is_string($data) || $data === '') {
        return;
    }
    $id = $connection->id;
    $buffer = ($buffers[$id] ?? '') . $data;
    while (($pos = strpos($buffer, "\r\n\r\n")) !== false) {
        $buffer = substr($buffer, $pos + 4);
        $connection->send(HttpResponse::RAW);
    }
    if ($buffer === '') {
        unset($buffers[$id]);
        return;
    }
    $buffers[$id] = $buffer;
};

$worker->onClose = static function (TcpConnection $connection) use (&$buffers): void {
    unset($buffers[$connection->id]);
};

Worker::runAll();
