<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Renesans\Benchmarks\Result;

$options = Result::parseOptions($argv);
$port = Result::intOption($options, 'port', 9101);
$mode = Result::stringOption($options, 'mode', 'basic');

if ($mode !== 'basic' && $mode !== 'framework') {
    fwrite(STDERR, "Unknown --mode={$mode}, expected basic or framework\n");
    exit(2);
}

$binary = getenv('FRANKENPHP_BIN') ?: '/usr/local/bin/frankenphp';

if (!is_executable($binary)) {
    fwrite(STDERR, "FrankenPHP binary not found: {$binary}\n");
    exit(1);
}

$worker = __DIR__ . '/frankenphp-worker.php';
$root = sys_get_temp_dir() . '/renesans-bench-frankenphp-root-' . getmypid() . '-' . $port;
$configPath = sys_get_temp_dir() . '/renesans-bench-frankenphp-' . getmypid() . '-' . $port . '.caddyfile';

if (!is_dir($root) && !mkdir($root, 0777, true) && !is_dir($root)) {
    fwrite(STDERR, "Failed to create FrankenPHP root: {$root}\n");
    exit(1);
}

$config = <<<CADDY
{
    admin off
    auto_https off
    frankenphp {
        num_threads 1
    }
}

:{$port} {
    root * {$root}
    php_server {
        file_server off
        worker {
            file {$worker}
            num 1
            match /*
            env BENCH_MODE {$mode}
        }
    }
}
CADDY;

if (file_put_contents($configPath, $config . "\n") === false) {
    fwrite(STDERR, "Failed to write FrankenPHP config: {$configPath}\n");
    exit(1);
}

pcntl_exec($binary, ['run', '--config', $configPath, '--adapter', 'caddyfile']);
