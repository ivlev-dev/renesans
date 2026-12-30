<?php

declare(strict_types=1);

require __DIR__ . '/../../../../vendor/autoload.php';

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\EventLoop\EventLoop;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use Renesans\Application\Runtime\HttpServerWorker;
use Renesans\Runtime\Runtime;
use Renesans\Runtime\RuntimeOptions;
use Renesans\Server\ServerOptions;

use function Renesans\Coroutine\delay;

$mode = $argv[1] ?? '';
$logFile = $argv[2] ?? '';
$target = $argv[3] ?? '';

$envInt = static function (string $name, ?int $default = null): ?int {
    $value = getenv($name);

    return is_string($value) && $value !== '' ? (int) $value : $default;
};
$envFloat = static function (string $name, ?float $default = null): ?float {
    $value = getenv($name);

    return is_string($value) && $value !== '' ? (float) $value : $default;
};
$envNullableFloat = static function (string $name): ?float {
    $value = getenv($name);

    return is_string($value) && $value !== '' ? (float) $value : null;
};

$options = new RuntimeOptions(
    workers: $envInt('RUNTIME_WORKERS', 1) ?? 1,
    gracefulTimeout: $envFloat('RUNTIME_GRACEFUL', 2.0) ?? 2.0,
    maxRestarts: $envInt('RUNTIME_MAX_RESTARTS', 5) ?? 5,
    restartBackoff: $envFloat('RUNTIME_RESTART_BACKOFF', 0.05) ?? 0.05,
    maxRestartBackoff: $envFloat('RUNTIME_MAX_RESTART_BACKOFF', 0.5) ?? 0.5,
    restartResetSeconds: $envFloat('RUNTIME_RESTART_RESET', 0.0) ?? 0.0,
    memoryLimitMb: $envInt('RUNTIME_MEMORY_LIMIT_MB'),
    memoryCheckInterval: $envFloat('RUNTIME_MEMORY_CHECK_INTERVAL', 0.05) ?? 0.05,
    startupTimeout: $envFloat('RUNTIME_STARTUP_TIMEOUT', 5.0) ?? 5.0,
    reloadTimeout: $envFloat('RUNTIME_RELOAD_TIMEOUT', 30.0) ?? 30.0,
    maxReloadAttempts: $envInt('RUNTIME_MAX_RELOAD_ATTEMPTS', 3) ?? 3,
    commandReadyFallback: $envNullableFloat('RUNTIME_COMMAND_READY_FALLBACK'),
);

$logger = static function (string $level, string $message, array $context) use ($logFile): void {
    if ($logFile === '') {
        return;
    }

    file_put_contents(
        $logFile,
        (string) json_encode(['level' => $level, 'message' => $message, 'context' => $context]) . "\n",
        FILE_APPEND | LOCK_EX,
    );
};

if ($mode === 'http-command') {
    $runtime = new Runtime(
        [PHP_BINARY, __DIR__ . '/http_worker.php', $target],
        $options,
        $logger,
    );
} elseif ($mode === 'http-factory') {
    $address = $target;
    $runtime = new Runtime(
        static function (int $workerId) use ($address): HttpServerWorker {
            $loop = new EventLoop();
            $server = new HttpServer($address, new ServerOptions(reusePort: true), $loop);
            $server->setHandler(static function (ServerRequestInterface $request) use ($workerId): ResponseInterface {
                return new Response(
                    200,
                    ['Content-Type' => 'text/plain'],
                    (string) json_encode([
                        'pid' => getmypid(),
                        'factory' => $workerId,
                        'path' => $request->getUri()->getPath(),
                    ]),
                );
            });

            return new HttpServerWorker($server, $loop, 5.0);
        },
        $options,
        $logger,
    );
} elseif ($mode === 'http-factory-no-reuseport') {
    $address = $target;
    $runtime = new Runtime(
        static function () use ($address): HttpServerWorker {
            $loop = new EventLoop();
            $server = new HttpServer($address, new ServerOptions(reusePort: false), $loop);
            $server->setHandler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
                200,
                ['Content-Type' => 'text/plain'],
                (string) json_encode(['pid' => getmypid(), 'path' => $request->getUri()->getPath()]),
            ));

            return new HttpServerWorker($server, $loop, 5.0);
        },
        $options,
        $logger,
    );
} elseif ($mode === 'http-factory-reload-hang') {
    $address = $target;
    $runtime = new Runtime(
        static function () use ($address): HttpServerWorker {
            if ((int) getenv('RENESANS_WORKER_GENERATION') > 1) {
                for (;;) {
                    usleep(100000);
                }
            }

            $loop = new EventLoop();
            $server = new HttpServer($address, new ServerOptions(reusePort: true), $loop);
            $server->setHandler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
                200,
                ['Content-Type' => 'text/plain'],
                (string) json_encode(['pid' => getmypid(), 'path' => $request->getUri()->getPath()]),
            ));

            return new HttpServerWorker($server, $loop, 5.0);
        },
        $options,
        $logger,
    );
} elseif ($mode === 'http-factory-reload-crash') {
    $address = $target;
    $runtime = new Runtime(
        static function () use ($address): HttpServerWorker {
            if ((int) getenv('RENESANS_WORKER_GENERATION') > 1) {
                throw new RuntimeException('new generation failed to start');
            }

            $loop = new EventLoop();
            $server = new HttpServer($address, new ServerOptions(reusePort: true), $loop);
            $server->setHandler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
                200,
                ['Content-Type' => 'text/plain'],
                (string) json_encode(['pid' => getmypid(), 'path' => $request->getUri()->getPath()]),
            ));

            return new HttpServerWorker($server, $loop, 5.0);
        },
        $options,
        $logger,
    );
} elseif ($mode === 'command') {
    $command = json_decode($target, true);
    $runtime = new Runtime(is_array($command) ? array_values(array_map('strval', $command)) : $target, $options, $logger);
} elseif ($mode === 'http-factory-slot-reload-crash') {
    $address = $target;
    $runtime = new Runtime(
        static function (int $workerId) use ($address): HttpServerWorker {
            if ((int) getenv('RENESANS_WORKER_GENERATION') > 1 && $workerId === 0) {
                throw new RuntimeException('slot 0 failed to start');
            }

            $loop = new EventLoop();
            $server = new HttpServer($address, new ServerOptions(reusePort: true), $loop);
            $server->setHandler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
                200,
                ['Content-Type' => 'text/plain'],
                (string) json_encode(['pid' => getmypid(), 'path' => $request->getUri()->getPath()]),
            ));

            return new HttpServerWorker($server, $loop, 5.0);
        },
        $options,
        $logger,
    );
} elseif ($mode === 'factory-http-auto') {
    $address = $target;
    $runtime = new Runtime(
        static function () use ($address): HttpServer {
            $loop = new EventLoop();
            $server = new HttpServer($address, new ServerOptions(reusePort: true), $loop);
            $server->setHandler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
                200,
                ['Content-Type' => 'text/plain'],
                'auto:' . getmypid(),
            ));

            return $server;
        },
        $options,
        $logger,
        static function (mixed $worker) use ($options): \Renesans\Runtime\WorkerInterface {
            if ($worker instanceof HttpServer) {
                return new HttpServerWorker($worker, $worker->getLoop(), $options->gracefulTimeout);
            }

            throw new \RuntimeException('Unsupported worker type in fixture');
        },
    );
} else {
    fwrite(STDERR, 'unknown mode: ' . $mode . PHP_EOL);
    exit(2);
}

exit($runtime->run());
