<?php

declare(strict_types=1);

namespace Renesans\Queue\Internal;

use InvalidArgumentException;
use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Future;
use Renesans\Queue\ClockInterface;
use Renesans\Queue\QueueLeaseRenewalInterface;
use Renesans\Queue\QueueMessage;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class LeaseRenewer
{
    private ?CancellationSource $cancellation = null;

    /** @var Future<mixed>|null */
    private ?Future $future = null;

    private bool $started = false;

    /** @var (\Closure(\Throwable): void)|null */
    private readonly ?\Closure $onError;

    public function __construct(
        private readonly QueueLeaseRenewalInterface $driver,
        private readonly QueueMessage $message,
        private readonly ClockInterface $clock,
        private readonly int $visibilityTimeout,
        ?callable $onError = null,
    ) {
        if ($this->visibilityTimeout < 1) {
            throw new InvalidArgumentException('Visibility timeout must be at least 1 second');
        }

        $this->onError = $onError === null ? null : \Closure::fromCallable($onError);
    }

    public function start(): void
    {
        if ($this->started || Coroutine::getCurrent() === null) {
            return;
        }

        $this->started = true;
        $interval = max(0.02, min($this->visibilityTimeout / 10.0, 5.0));
        $source = new CancellationSource();
        $token = $source->getToken();
        $this->cancellation = $source;
        $driver = $this->driver;
        $message = $this->message;
        $clock = $this->clock;
        $timeout = $this->visibilityTimeout;
        $onError = $this->onError;

        $this->future = async(static function () use (
            $interval,
            $token,
            $driver,
            $message,
            $clock,
            $timeout,
            $onError,
        ): void {
            try {
                while (!$token->isCancelled()) {
                    delay($interval, $token);

                    try {
                        $driver->renew($message, $clock->now(), $timeout);
                    } catch (\Throwable $error) {
                        if ($onError !== null) {
                            try {
                                $onError($error);
                            } catch (\Throwable) {
                            }
                        }
                    }
                }
            } catch (\Throwable) {
                return;
            }
        });
    }

    public function stop(): void
    {
        if (!$this->started) {
            return;
        }

        $this->started = false;
        $cancellation = $this->cancellation;
        $future = $this->future;
        $this->cancellation = null;
        $this->future = null;

        if ($cancellation !== null) {
            try {
                $cancellation->cancel();
            } catch (\Throwable) {
            }
        }

        if ($future !== null) {
            try {
                $future->await();
            } catch (\Throwable) {
            }
        }
    }
}
