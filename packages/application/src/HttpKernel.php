<?php

declare(strict_types=1);

namespace Renesans\Application;

use Renesans\Application\Exception\ApplicationException;
use Renesans\Application\Internal\HttpKernelConfigurator;
use Renesans\Application\Internal\HttpServerFactory;
use Renesans\Application\Internal\HttpServerOptionsFactory;
use Renesans\Coroutine\Coroutine;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\SignalWatcher;
use Renesans\Http\HttpServer;

final class HttpKernel
{
    private readonly HttpKernelConfigurator $configurator;

    private readonly HttpServerOptionsFactory $optionsFactory;

    private readonly HttpServerFactory $serverFactory;

    private readonly Application $app;

    private ?HttpServer $server = null;

    private bool $configured = false;

    public function __construct(Application $app, ?HttpServer $server = null)
    {
        $this->app = $app;

        if ($server !== null) {
            $this->server = $server;
        }

        $this->configurator = new HttpKernelConfigurator($app);
        $this->optionsFactory = new HttpServerOptionsFactory($app);
        $this->serverFactory = new HttpServerFactory($app);
    }

    public function getHttpServer(): HttpServer
    {
        if ($this->server === null) {
            $address = $this->app->config('http.address', '127.0.0.1:8080');

            if (!is_string($address)) {
                throw new ApplicationException("Configuration 'http.address' must be a string");
            }

            $options = $this->optionsFactory->buildOptions();
            $serverOptions = $this->optionsFactory->buildServerOptions();
            $this->server = $this->serverFactory->buildServer($address, $serverOptions, $options);
        }

        if (!$this->configured) {
            $this->configurator->configure($this->server);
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

        $watcher = null;
        $reloadWatcher = null;

        if (\extension_loaded('pcntl') && \function_exists('pcntl_signal')) {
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
                                // Best-effort shutdown: cancelled signal watcher must not mask shutdown.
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
                        // TLS reload failure is retried on the next signal; the event loop must stay alive.
                    }
                },
            );
        }

        try {
            $loop->run();
        } finally {
            foreach ([$watcher, $reloadWatcher] as $signalWatcher) {
                if ($signalWatcher === null) {
                    continue;
                }

                try {
                    $signalWatcher->cancel();
                } catch (\Throwable) {
                    // Best-effort cleanup: cancelling signal watchers during shutdown must not throw.
                }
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
}
