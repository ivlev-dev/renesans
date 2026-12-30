<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests\Support;

use Renesans\WebSocket\Exception\TimeoutException;
use Renesans\WebSocket\Internal\Frame;
use Renesans\WebSocket\Internal\FrameParser;
use Renesans\WebSocket\Internal\Transport;

use function Renesans\Coroutine\delay;

final class ScriptedTransport implements Transport
{
    /** @var list<string> */
    public array $written = [];

    public bool $closed = false;

    public bool $throwTimeoutOnEmpty = false;

    public float $writeDelay = 0.0;

    public bool $detectConcurrentWrite = false;

    public ?\Throwable $writeError = null;

    private bool $writing = false;

    /** @var list<string> */
    private array $chunks;

    /**
     * @param list<string> $chunks
     */
    public function __construct(array $chunks = [], private readonly ?string $remoteAddress = '127.0.0.1:9999')
    {
        $this->chunks = $chunks;
    }

    public function push(string $chunk): void
    {
        $this->chunks[] = $chunk;
    }

    public function read(?float $timeout = null): string
    {
        if ($this->chunks === []) {
            if ($this->throwTimeoutOnEmpty && $timeout !== null && $timeout > 0.0) {
                throw new TimeoutException('Read timed out');
            }

            return '';
        }

        return \array_shift($this->chunks);
    }

    public function write(string $data, ?float $timeout = null): void
    {
        if ($this->detectConcurrentWrite && $this->writing) {
            throw new \RuntimeException('Concurrent write detected');
        }

        $this->writing = true;

        try {
            if ($this->writeDelay > 0.0) {
                if ($timeout !== null && $timeout > 0.0 && $timeout < $this->writeDelay) {
                    delay($timeout);

                    throw new TimeoutException('Write timed out');
                }

                delay($this->writeDelay);
            }

            if ($this->writeError !== null) {
                throw $this->writeError;
            }

            $this->written[] = $data;
        } finally {
            $this->writing = false;
        }
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function getRemoteAddress(): ?string
    {
        return $this->remoteAddress;
    }

    /**
     * @return list<Frame>
     */
    public function writtenFrames(bool $expectMasked): array
    {
        $parser = new FrameParser($expectMasked, 16_777_216);
        $frames = [];

        foreach ($this->written as $chunk) {
            foreach ($parser->push($chunk) as $frame) {
                $frames[] = $frame;
            }
        }

        return $frames;
    }

    public function writtenBytes(): string
    {
        return \implode('', $this->written);
    }
}
