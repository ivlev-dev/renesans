<?php

declare(strict_types=1);

namespace Renesans\DevServer;

interface FileWatcherInterface
{
    public function nextBatch(float $timeoutSeconds): ?FileChangeBatch;

    public function close(): void;
}
