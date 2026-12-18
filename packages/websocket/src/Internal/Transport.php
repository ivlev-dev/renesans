<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Internal;

use Renesans\WebSocket\Exception\ConnectionClosedException;
use Renesans\WebSocket\Exception\TimeoutException;

/**
 * @internal
 */
interface Transport
{
    /**
     * @throws TimeoutException
     */
    public function read(?float $timeout = null): string;

    /**
     * @throws TimeoutException
     * @throws ConnectionClosedException
     */
    public function write(string $data, ?float $timeout = null): void;

    public function close(): void;

    public function isClosed(): bool;

    public function getRemoteAddress(): ?string;
}
