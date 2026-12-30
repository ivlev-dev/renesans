<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Renesans\Benchmarks\PhpCommand;
use Renesans\Benchmarks\Result;

$options = Result::parseOptions($argv);
$port = Result::intOption($options, 'port', 9101);
$mode = Result::stringOption($options, 'mode', 'basic');

if ($mode !== 'basic' && $mode !== 'framework') {
    fwrite(STDERR, "Unknown --mode={$mode}, expected basic or framework\n");
    exit(2);
}

$rr = getenv('RR_BIN') ?: '/usr/local/bin/rr';

if (!is_executable($rr)) {
    fwrite(STDERR, "RoadRunner binary not found: {$rr}\n");
    exit(1);
}

$worker = __DIR__ . '/roadrunner-worker.php';
$workerCommand = implode(' ', PhpCommand::script($worker));
$configPath = sys_get_temp_dir() . '/renesans-bench-rr-' . getmypid() . '-' . $port . '.yaml';
$rpcPort = $port + 5000;

$config = <<<YAML
version: '3'

rpc:
  listen: tcp://127.0.0.1:{$rpcPort}

server:
  command: "{$workerCommand}"
  env:
    BENCH_MODE: "{$mode}"

logs:
  mode: production
  level: error
  output: stderr
  err_output: stderr

http:
  address: 127.0.0.1:{$port}
  access_logs: false
  middleware: []
  pool:
    num_workers: 1
    max_jobs: 0
    debug: false
YAML;

if (file_put_contents($configPath, $config . "\n") === false) {
    fwrite(STDERR, "Failed to write RoadRunner config: {$configPath}\n");
    exit(1);
}

pcntl_exec($rr, ['serve', '-c', $configPath]);
