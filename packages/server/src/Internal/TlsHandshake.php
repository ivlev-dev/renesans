<?php

declare(strict_types=1);

namespace Renesans\Server\Internal;

use Renesans\EventLoop\StreamWatcher;
use Renesans\EventLoop\Timer;

final class TlsHandshake
{
    public ?StreamWatcher $watcher = null;

    public ?Timer $timer = null;

    /**
     * @param resource $stream
     */
    public function __construct(
        public readonly mixed $stream,
        public readonly string $peer,
        public readonly string $local,
    ) {
    }
}
