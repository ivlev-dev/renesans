<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

interface ResponseBodySource
{
    public function readChunk(int $maxBytes, bool $wait, ?int $deadline): string;

    public function isComplete(): bool;

    public function getLength(): ?int;

    public function close(): void;
}
