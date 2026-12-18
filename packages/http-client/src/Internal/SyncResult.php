<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Psr\Http\Message\ResponseInterface;

final class SyncResult
{
    private bool $done = false;

    private ?ResponseInterface $response = null;

    private ?\Throwable $error = null;

    private int $checks = 0;

    public function reset(): void
    {
        $this->done = false;
        $this->response = null;
        $this->error = null;
    }

    public function complete(ResponseInterface $response): void
    {
        $this->response = $response;
        $this->done = true;
    }

    public function fail(\Throwable $error): void
    {
        $this->error = $error;
        $this->done = true;
    }

    /**
     * @phpstan-impure
     */
    public function isDone(): bool
    {
        $this->checks++;

        return $this->done;
    }

    public function take(): ResponseInterface
    {
        $error = $this->error;
        $response = $this->response;
        $this->error = null;
        $this->response = null;
        $this->done = false;

        if ($error !== null) {
            throw $error;
        }

        if ($response === null) {
            throw new \LogicException('Synchronous HTTP request completed without a response');
        }

        return $response;
    }
}
