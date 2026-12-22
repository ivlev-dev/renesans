<?php

declare(strict_types=1);

namespace Renesans\Application\Runtime;

use Renesans\Coroutine\Coroutine;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\SignalWatcher;
use Renesans\Http\HttpServer;
use Renesans\Runtime\WorkerInterface;
use Throwable;

final class HttpServerWorker implements WorkerInterface
{
    private readonly EventLoop $loop;

    private readonly float $gracefulTimeout;

    /** @var (\Closure(Throwable): void)|null */
    private readonly ?\Closure $onError;

    private ?SignalWatcher $signalWatcher = null;

    private bool $started = false;

    private bool $stopping = false;

    public function __construct(
        private readonly HttpServer $server,
        ?EventLoop $loop = null,
        ?float $gracefulTimeout = null,
        ?callable $onError = null,
    ) {
        $this->loop = $loop ?? $server->getLoop();
        $this->gracefulTimeout = $gracefulTimeout ?? 5.0;
        $this->onError = $onError === null ? null : \Closure::fromCallable($onError);

        if (!\is_finite($this->gracefulTimeout) || $this->gracefulTimeout < 0.0) {
            throw new \InvalidArgumentException('Graceful timeout must be a finite non-negative number');
        }
    }

    public function start(): void
    {
        if ($this->started) {
            throw new \LogicException('Worker is already started');
        }

        $this->server->start();
        $this->started = true;

        if (\extension_loaded('pcntl') && \function_exists('pcntl_signal')) {
            $this->signalWatcher = $this->loop->onSignal(
                [\SIGTERM, \SIGINT, \SIGHUP, \SIGUSR1],
                $this->handleSignal(...),
            );
        }
    }

    public function run(): void
    {
        if (!$this->started) {
            $this->start();
        }

        try {
            $this->loop->run();
        } finally {
            $this->cancelSignalWatcher();

            if ($this->server->isRunning()) {
                $this->server->stop(0.0);
            }
        }
    }

    public function stop(?float $timeout = null): void
    {
        if ($this->loop->isRunning()) {
            $this->stopping = true;
            $gracefulTimeout = $timeout ?? $this->gracefulTimeout;

            Coroutine::createOn($this->loop, function () use ($gracefulTimeout): void {
                try {
                    if ($this->server->isRunning()) {
                        $this->server->stop($gracefulTimeout);
                    }
                } finally {
                    $this->loop->stop();
                }
            });

            return;
        }

        if ($this->server->isRunning()) {
            $this->server->stop($timeout ?? $this->gracefulTimeout);
        }
    }

    public function reload(): void
    {
        $this->server->reloadTlsCertificates();
    }

    public function getServer(): HttpServer
    {
        return $this->server;
    }

    private function handleSignal(int $signal, SignalWatcher $watcher): void
    {
        if ($signal === \SIGTERM || $signal === \SIGINT) {
            if ($this->stopping) {
                if ($this->server->isRunning()) {
                    $this->server->stop(0.0);
                }

                $this->loop->stop();

                return;
            }

            $this->stopping = true;

            Coroutine::createOn($this->loop, function () use ($watcher): void {
                try {
                    if ($this->server->isRunning()) {
                        $this->server->stop($this->gracefulTimeout);
                    }
                } finally {
                    try {
                        $watcher->cancel();
                    } catch (Throwable) {
                        // Best-effort shutdown: cancelling the signal watcher must not break loop stop.
                    }

                    $this->loop->stop();
                }
            });

            return;
        }

        try {
            $this->reload();
        } catch (Throwable $error) {
            if ($this->onError !== null) {
                ($this->onError)($error);
            }
        }
    }

    private function cancelSignalWatcher(): void
    {
        $watcher = $this->signalWatcher;
        $this->signalWatcher = null;

        if ($watcher !== null && $watcher->isActive()) {
            try {
                $watcher->cancel();
            } catch (Throwable) {
                // Best-effort shutdown: cancelling the signal watcher must not break loop stop.
            }
        }
    }
}
