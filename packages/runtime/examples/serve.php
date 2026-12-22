<?php

declare(strict_types=1);

require __DIR__ . '/../../../vendor/autoload.php';

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\EventLoop\EventLoop;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use Renesans\Application\Runtime\HttpServerWorker;
use Renesans\Runtime\Runtime;
use Renesans\Runtime\RuntimeOptions;
use Renesans\Server\ServerOptions;
use Renesans\Server\TlsOptions;

$env = static function (string $name, ?string $default = null): ?string {
    $value = getenv($name);

    return is_string($value) && $value !== '' ? $value : $default;
};
$envInt = static function (string $name, ?int $default = null) use ($env): ?int {
    $value = $env($name);

    return $value === null ? $default : (int) $value;
};
$envFloat = static function (string $name, float $default) use ($env): float {
    $value = $env($name);

    return $value === null ? $default : (float) $value;
};

$address = $env('RENESANS_ADDRESS', '0.0.0.0:8080') ?? '0.0.0.0:8080';
$tlsCert = $env('RENESANS_TLS_CERT');
$tlsKey = $env('RENESANS_TLS_KEY');
$tlsPassphrase = $env('RENESANS_TLS_PASSPHRASE');
$tls = $tlsCert === null ? null : new TlsOptions(
    localCert: $tlsCert,
    localKey: $tlsKey,
    passphrase: $tlsPassphrase,
    alpnProtocols: ['h2', 'http/1.1'],
);

$serverOptions = new ServerOptions(
    maxConnections: $envInt('RENESANS_MAX_CONNECTIONS', 10000) ?? 10000,
    readTimeout: $envFloat('RENESANS_READ_TIMEOUT', 30.0),
    writeTimeout: $envFloat('RENESANS_WRITE_TIMEOUT', 30.0),
    idleTimeout: $envFloat('RENESANS_IDLE_TIMEOUT', 60.0),
    reusePort: true,
    tls: $tls,
);

$options = new RuntimeOptions(
    workers: $envInt('RENESANS_WORKERS', 4) ?? 4,
    gracefulTimeout: $envFloat('RENESANS_GRACEFUL_TIMEOUT', 10.0),
    maxRestarts: $envInt('RENESANS_MAX_RESTARTS', 5),
    restartBackoff: $envFloat('RENESANS_RESTART_BACKOFF', 0.2),
    maxRestartBackoff: $envFloat('RENESANS_MAX_RESTART_BACKOFF', 5.0),
    restartResetSeconds: $envFloat('RENESANS_RESTART_RESET_SECONDS', 60.0),
    memoryLimitMb: $envInt('RENESANS_MEMORY_LIMIT_MB', 256),
    memoryCheckInterval: $envFloat('RENESANS_MEMORY_CHECK_INTERVAL', 0.5),
    startupTimeout: $envFloat('RENESANS_STARTUP_TIMEOUT', 10.0),
);

$logger = static function (string $level, string $message, array $context): void {
    fwrite(
        STDERR,
        (string) json_encode([
            'time' => gmdate('c'),
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ]) . PHP_EOL,
    );
};

$runtime = new Runtime(
    static function (int $workerId) use ($address, $serverOptions): HttpServerWorker {
        $loop = new EventLoop();
        $server = new HttpServer($address, $serverOptions, $loop);
        $server->setHandler(static function (ServerRequestInterface $request) use ($workerId): ResponseInterface {
            return new Response(
                200,
                ['Content-Type' => 'application/json'],
                (string) json_encode([
                    'pid' => getmypid(),
                    'worker' => $workerId,
                    'generation' => getenv('RENESANS_WORKER_GENERATION'),
                    'path' => $request->getUri()->getPath(),
                ]),
            );
        });

        return new HttpServerWorker($server, $loop, 10.0);
    },
    $options,
    $logger,
);

exit($runtime->run());
