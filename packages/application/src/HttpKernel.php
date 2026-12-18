<?php

declare(strict_types=1);

namespace Renesans\Application;

use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Application\Exception\ApplicationException;
use Renesans\Coroutine\Coroutine;
use Renesans\EventLoop\SignalWatcher;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;

final class HttpKernel
{
    private readonly Application $app;

    private ?HttpServer $server = null;

    private bool $configured = false;

    public function __construct(Application $app, ?HttpServer $server = null)
    {
        $this->app = $app;

        if ($server !== null) {
            $this->server = $server;
        }
    }

    public function getHttpServer(): HttpServer
    {
        if ($this->server === null) {
            $address = $this->app->config('http.address', '127.0.0.1:8080');

            if (!is_string($address)) {
                throw new ApplicationException("Configuration 'http.address' must be a string");
            }

            $options = $this->buildOptions();
            $this->server = new HttpServer($address, null, $this->app->getLoop(), $options);
        }

        if (!$this->configured) {
            $this->configure();
            $this->configured = true;
        }

        return $this->server;
    }

    public function start(): void
    {
        if (!$this->app->isBooted()) {
            $this->app->boot();
        }

        $this->getHttpServer()->start();
    }

    public function stop(?float $timeout = null): void
    {
        if ($this->server !== null && $this->server->isRunning()) {
            $this->server->stop($timeout);
        }

        $this->app->getLoop()->stop();
    }

    public function run(): void
    {
        $this->start();
        $server = $this->getHttpServer();
        $loop = $this->app->getLoop();
        $shutdownTimeout = $this->resolveShutdownTimeout();
        $shutdownStarted = false;

        $watcher = $loop->onSignal(
            [\SIGTERM, \SIGINT],
            function (int $signal, SignalWatcher $signalWatcher) use ($server, $loop, $shutdownTimeout, &$shutdownStarted): void {
                if ($shutdownStarted) {
                    if ($server->isRunning()) {
                        $server->stop(0.0);
                    }

                    $loop->stop();

                    return;
                }

                $shutdownStarted = true;

                Coroutine::createOn($loop, function () use ($server, $loop, $signalWatcher, $shutdownTimeout): void {
                    try {
                        if ($server->isRunning()) {
                            $server->stop($shutdownTimeout);
                        }
                    } finally {
                        try {
                            $signalWatcher->cancel();
                        } catch (\Throwable) {
                        }

                        $loop->stop();
                    }
                });
            },
        );

        $reloadWatcher = $loop->onSignal(
            [\SIGHUP, \SIGUSR1],
            function () use ($server): void {
                if (!$server->isRunning()) {
                    return;
                }

                try {
                    $server->reloadTlsCertificates();
                } catch (\Throwable) {
                }
            },
        );

        try {
            $loop->run();
        } finally {
            try {
                $watcher->cancel();
            } catch (\Throwable) {
            }

            try {
                $reloadWatcher->cancel();
            } catch (\Throwable) {
            }

            if ($server->isRunning()) {
                $server->stop(0.0);
            }

            $this->app->shutdown();
        }
    }

    public function isRunning(): bool
    {
        return $this->server !== null && $this->server->isRunning();
    }

    private function configure(): void
    {
        $server = $this->server;

        if ($server === null) {
            return;
        }

        $handler = $this->resolveHandler($this->app->config('http.handler'));

        if (!$handler instanceof RequestHandlerInterface && !is_callable($handler)) {
            throw new ApplicationException(
                'HTTP handler must be a callable or implement ' . RequestHandlerInterface::class,
            );
        }

        $server->setHandler($handler);

        $middleware = $this->app->config('http.middleware', []);

        if (!is_array($middleware)) {
            throw new ApplicationException("Configuration 'http.middleware' must be an array");
        }

        foreach ($middleware as $item) {
            $resolved = $this->resolveServiceOrValue($item, 'http.middleware');

            if (!$resolved instanceof MiddlewareInterface && !is_callable($resolved)) {
                throw new ApplicationException(
                    'HTTP middleware must be a callable or implement ' . MiddlewareInterface::class,
                );
            }

            $server->use($resolved);
        }

        $errorHandler = $this->app->config('http.error_handler');

        if ($errorHandler !== null) {
            $resolved = $this->resolveServiceOrValue($errorHandler, 'http.error_handler');

            if (!is_callable($resolved)) {
                throw new ApplicationException('HTTP error handler must be callable');
            }

            $server->setErrorHandler($resolved);
        }
    }

    private function resolveHandler(mixed $handler): mixed
    {
        if ($handler === null) {
            throw new ApplicationException("Configuration 'http.handler' is required");
        }

        if ($handler instanceof RequestHandlerInterface || is_callable($handler)) {
            return $handler;
        }

        if (!is_string($handler)) {
            throw new ApplicationException(
                'HTTP handler must be a string, a callable or implement ' . RequestHandlerInterface::class,
            );
        }

        return $this->resolveString($handler, 'http.handler');
    }

    private function resolveServiceOrValue(mixed $value, string $configKey): mixed
    {
        if ($value instanceof MiddlewareInterface || is_callable($value)) {
            return $value;
        }

        if (!is_string($value)) {
            throw new ApplicationException("Configuration '$configKey' entries must be strings or callables");
        }

        return $this->resolveString($value, $configKey);
    }

    private function resolveString(string $id, string $configKey): mixed
    {
        if ($this->app->has($id) || class_exists($id)) {
            return $this->app->get($id);
        }

        if (is_callable($id)) {
            return $id;
        }

        throw new ApplicationException("Cannot resolve '$id' from configuration '$configKey'");
    }

    private function resolveShutdownTimeout(): float
    {
        $value = $this->app->config('http.shutdown_timeout', 5.0);

        if (!is_int($value) && !is_float($value)) {
            throw new ApplicationException("Configuration 'http.shutdown_timeout' must be a number");
        }

        $timeout = (float) $value;

        if (!is_finite($timeout) || $timeout < 0.0) {
            throw new ApplicationException("Configuration 'http.shutdown_timeout' must be a finite non-negative number");
        }

        return $timeout;
    }

    private function buildOptions(): HttpServerOptions
    {
        $raw = $this->app->config('http.options', []);

        if (!is_array($raw)) {
            throw new ApplicationException("Configuration 'http.options' must be an array");
        }

        $mapping = [
            'max_request_line_bytes' => ['maxRequestLineBytes', 'int'],
            'max_header_bytes' => ['maxHeaderBytes', 'int'],
            'max_header_count' => ['maxHeaderCount', 'int'],
            'max_body_bytes' => ['maxBodyBytes', 'int'],
            'keep_alive_timeout' => ['keepAliveTimeout', 'float'],
            'read_chunk_size' => ['readChunkSize', 'int'],
            'include_date_header' => ['includeDateHeader', 'bool'],
        ];

        $defaults = new HttpServerOptions();
        $values = [
            'maxRequestLineBytes' => $defaults->maxRequestLineBytes,
            'maxHeaderBytes' => $defaults->maxHeaderBytes,
            'maxHeaderCount' => $defaults->maxHeaderCount,
            'maxBodyBytes' => $defaults->maxBodyBytes,
            'keepAliveTimeout' => $defaults->keepAliveTimeout,
            'readChunkSize' => $defaults->readChunkSize,
            'includeDateHeader' => $defaults->includeDateHeader,
        ];

        foreach ($raw as $key => $value) {
            if (!is_string($key) || !isset($mapping[$key])) {
                throw new ApplicationException("Unknown HTTP option '" . (string) $key . "'");
            }

            [$property, $type] = $mapping[$key];

            if ($type === 'int' && !is_int($value)) {
                throw new ApplicationException("HTTP option '$key' must be an integer");
            }

            if ($type === 'float' && !is_int($value) && !is_float($value)) {
                throw new ApplicationException("HTTP option '$key' must be a number");
            }

            if ($type === 'bool' && !is_bool($value)) {
                throw new ApplicationException("HTTP option '$key' must be a boolean");
            }

            $values[$property] = $type === 'float' ? (float) $value : $value;
        }

        return new HttpServerOptions(
            maxRequestLineBytes: $values['maxRequestLineBytes'],
            maxHeaderBytes: $values['maxHeaderBytes'],
            maxHeaderCount: $values['maxHeaderCount'],
            maxBodyBytes: $values['maxBodyBytes'],
            keepAliveTimeout: $values['keepAliveTimeout'],
            readChunkSize: $values['readChunkSize'],
            includeDateHeader: $values['includeDateHeader'],
        );
    }
}
