<?php

declare(strict_types=1);

namespace Renesans\WebSocket;

final class WebSocketClientFactory
{
    public function __construct(
        private readonly ?WebSocketOptions $options = null,
        private readonly ?float $timeout = null,
    ) {
        if ($timeout !== null && (!\is_finite($timeout) || $timeout < 0.0)) {
            throw new \InvalidArgumentException('Timeout must be a finite non-negative number');
        }
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    public function connect(
        string $url,
        array $headers = [],
        ?WebSocketOptions $options = null,
        ?float $timeout = null,
    ): WebSocketConnection {
        return WebSocketClient::connect(
            $url,
            $headers,
            $options ?? $this->options,
            $timeout ?? $this->timeout,
        );
    }

    public function getOptions(): ?WebSocketOptions
    {
        return $this->options;
    }

    public function getTimeout(): ?float
    {
        return $this->timeout;
    }
}
