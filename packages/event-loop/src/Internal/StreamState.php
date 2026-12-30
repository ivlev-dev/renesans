<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Internal;

use Io\Poll\Watcher;
use Renesans\EventLoop\StreamWatcher;
use StreamPollHandle;

final class StreamState
{
    /**
     * @param resource $stream
     * @param \Closure(resource, StreamWatcher): void|null $onReadable
     * @param \Closure(resource, StreamWatcher): void|null $onWritable
     */
    public function __construct(
        public readonly int $id,
        public readonly mixed $stream,
        public readonly StreamPollHandle $handle,
        public ?Watcher $watcher,
        public ?\Closure $onReadable,
        public ?\Closure $onWritable,
        public bool $oneShot,
        public ?StreamWatcher $publicWatcher = null,
        public bool $active = true,
        public ?\Closure $cancelHandler = null,
    ) {
    }
}
