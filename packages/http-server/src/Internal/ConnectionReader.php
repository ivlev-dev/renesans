<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use InvalidArgumentException;
use Renesans\Server\Connection;
use Renesans\Server\Exception\TimeoutException;
use RuntimeException;

final class ConnectionReader
{
    private string $buffer = '';

    private int $offset = 0;

    private bool $eof = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly int $chunkSize,
    ) {
    }

    public function bufferedLength(): int
    {
        return \strlen($this->buffer) - $this->offset;
    }

    public function takeBuffered(): string
    {
        if ($this->offset === 0) {
            $data = $this->buffer;
        } else {
            $data = $this->offset >= \strlen($this->buffer)
                ? ''
                : \substr($this->buffer, $this->offset);
        }

        $this->buffer = '';
        $this->offset = 0;

        return $data;
    }

    /**
     * Waits until at least one byte is available in the internal buffer.
     *
     * Passing a null timeout uses the connection/server default timeout,
     * while an explicit 0.0 disables the timeout.
     */
    public function waitForData(?float $timeout = null, ?int $deadline = null): bool
    {
        if ($this->offset < \strlen($this->buffer)) {
            return true;
        }

        if ($this->eof) {
            return false;
        }

        return $this->fill($this->resolveDeadline($timeout, $deadline), $timeout);
    }

    public function peekPrefix(string $prefix, ?float $timeout = null, ?int $deadline = null): bool
    {
        $deadline = $this->resolveDeadline($timeout, $deadline);
        $prefixLength = \strlen($prefix);

        while (true) {
            $available = \strlen($this->buffer) - $this->offset;
            $compareLength = \min($available, $prefixLength);

            if ($compareLength > 0 && \substr_compare($this->buffer, $prefix, $this->offset, $compareLength) !== 0) {
                return false;
            }

            if ($available >= $prefixLength) {
                return true;
            }

            if ($this->eof) {
                return false;
            }

            $this->fill($deadline, $timeout);
        }
    }

    public function readUpTo(int $maxLength, ?float $timeout = null, ?int $deadline = null): string
    {
        if ($maxLength < 1) {
            return '';
        }

        $deadline = $this->resolveDeadline($timeout, $deadline);

        while ($this->offset === \strlen($this->buffer) && !$this->eof) {
            $this->fill($deadline, $timeout);
        }

        $available = \strlen($this->buffer) - $this->offset;

        if ($available === 0) {
            return '';
        }

        if ($available <= $maxLength) {
            $data = $this->offset === 0
                ? $this->buffer
                : \substr($this->buffer, $this->offset);
            $this->buffer = '';
            $this->offset = 0;

            return $data;
        }

        $data = \substr($this->buffer, $this->offset, $maxLength);
        $this->offset += $maxLength;

        return $data;
    }

    public function readLine(int $maxBytes, int $tooLongStatus, ?float $timeout = null, ?int $deadline = null): ?string
    {
        $deadline = $this->resolveDeadline($timeout, $deadline);

        while (true) {
            $available = \strlen($this->buffer) - $this->offset;
            $position = \strpos($this->buffer, "\n", $this->offset);

            if ($position !== false) {
                $lineEnd = $position;

                if ($position > $this->offset && $this->buffer[$position - 1] === "\r") {
                    $lineEnd--;
                }

                $lineLength = $lineEnd - $this->offset;

                if ($lineLength > $maxBytes) {
                    throw new HttpException($tooLongStatus);
                }

                $line = \substr($this->buffer, $this->offset, $lineLength);
                $advance = $position + 1 - $this->offset;
                $this->offset += $advance;

                if ($this->offset >= \strlen($this->buffer)) {
                    $this->buffer = '';
                    $this->offset = 0;
                }

                return $line;
            }

            if ($available > $maxBytes + 2) {
                throw new HttpException($tooLongStatus);
            }

            if ($this->eof) {
                if ($available === 0) {
                    return null;
                }

                $line = \substr($this->buffer, $this->offset);

                if (\strlen($line) > $maxBytes) {
                    throw new HttpException($tooLongStatus);
                }

                $this->buffer = '';
                $this->offset = 0;

                return $line;
            }

            $this->fill($deadline, $timeout);
        }
    }

    public function readHeaderBlock(int $maxBytes, int $tooLongStatus, ?float $timeout = null, ?int $deadline = null): string
    {
        $deadline = $this->resolveDeadline($timeout, $deadline);

        while (true) {
            $available = \strlen($this->buffer) - $this->offset;

            if ($available > 0 && $this->buffer[$this->offset] === "\r") {
                if ($available < 2) {
                    if ($this->eof) {
                        throw new HttpException(400, 'Unexpected end of headers');
                    }

                    $this->fill($deadline, $timeout);
                    continue;
                }

                if ($this->buffer[$this->offset + 1] === "\n") {
                    $this->offset += 2;

                    if ($this->offset >= \strlen($this->buffer)) {
                        $this->buffer = '';
                        $this->offset = 0;
                    }

                    return '';
                }
            }

            $position = \strpos($this->buffer, "\r\n\r\n", $this->offset);

            if ($position !== false) {
                $blockLength = $position - $this->offset;

                if ($blockLength + 2 > $maxBytes) {
                    throw new HttpException($tooLongStatus);
                }

                $block = \substr($this->buffer, $this->offset, $blockLength);
                $this->offset = $position + 4;

                if ($this->offset >= \strlen($this->buffer)) {
                    $this->buffer = '';
                    $this->offset = 0;
                }

                return $block;
            }

            if ($available > $maxBytes + 4) {
                throw new HttpException($tooLongStatus);
            }

            if ($this->eof) {
                throw new HttpException(400, 'Unexpected end of headers');
            }

            $this->fill($deadline, $timeout);
        }
    }

    /**
     * @return list<string>
     */
    public function readHeaderLines(
        int $maxLineBytes,
        int $maxTotalBytes,
        int $maxCount,
        int $tooLongStatus,
        ?float $timeout = null,
        ?int $deadline = null,
    ): array {
        $deadline = $this->resolveDeadline($timeout, $deadline);

        if ($this->offset > 0) {
            $this->buffer = $this->offset >= \strlen($this->buffer)
                ? ''
                : \substr($this->buffer, $this->offset);
            $this->offset = 0;
        }

        $lines = [];
        $scan = 0;
        $totalBytes = 0;
        $count = 0;

        while (true) {
            $bufferLength = \strlen($this->buffer);
            $position = \strpos($this->buffer, "\n", $scan);

            if ($position !== false) {
                $lineStart = $scan;
                $lineEnd = $position;

                if ($lineEnd > $lineStart && $this->buffer[$lineEnd - 1] === "\r") {
                    $lineEnd--;
                }

                $line = \substr($this->buffer, $lineStart, $lineEnd - $lineStart);
                $scan = $position + 1;

                if ($line === '') {
                    $this->buffer = \substr($this->buffer, $scan);
                    $this->offset = 0;

                    return $lines;
                }

                if (\strlen($line) > $maxLineBytes) {
                    throw new HttpException($tooLongStatus);
                }

                $totalBytes += $scan - $lineStart;

                if ($totalBytes > $maxTotalBytes) {
                    throw new HttpException($tooLongStatus);
                }

                $lines[] = $line;
                $count++;

                if ($count > $maxCount) {
                    throw new HttpException($tooLongStatus);
                }

                continue;
            }

            $pending = $bufferLength - $scan;

            if ($pending > $maxLineBytes + 2 || $totalBytes + $pending > $maxTotalBytes + 2) {
                throw new HttpException($tooLongStatus);
            }

            if ($this->eof) {
                throw new HttpException(400, 'Unexpected end of headers');
            }

            $this->fill($deadline, $timeout);
        }
    }

    public function readExact(int $length, ?float $timeout = null, ?int $deadline = null): string
    {
        if ($length === 0) {
            return '';
        }

        $deadline = $this->resolveDeadline($timeout, $deadline);
        $result = '';
        $remaining = $length;

        while ($remaining > 0) {
            $available = \strlen($this->buffer) - $this->offset;

            if ($available > 0) {
                $take = \min($available, $remaining);
                $result .= \substr($this->buffer, $this->offset, $take);
                $remaining -= $take;

                if ($take === $available) {
                    $this->buffer = '';
                    $this->offset = 0;
                } else {
                    $this->offset += $take;
                }

                continue;
            }

            if ($this->eof) {
                throw new HttpException(400, 'Unexpected end of request body');
            }

            $this->fill($deadline, $timeout);
        }

        return $result;
    }

    /**
     * @param resource $target
     */
    public function readInto(int $length, mixed $target, ?float $timeout = null, ?int $deadline = null): void
    {
        $deadline = $this->resolveDeadline($timeout, $deadline);
        $remaining = $length;

        while ($remaining > 0) {
            $available = \strlen($this->buffer) - $this->offset;

            if ($available > 0) {
                $take = \min($available, $remaining);
                $chunk = \substr($this->buffer, $this->offset, $take);
                $remaining -= $take;

                if ($take === $available) {
                    $this->buffer = '';
                    $this->offset = 0;
                } else {
                    $this->offset += $take;
                }

                $this->writeAll($target, $chunk);

                continue;
            }

            if ($this->eof) {
                throw new HttpException(400, 'Unexpected end of request body');
            }

            $this->fill($deadline, $timeout);
        }
    }

    /**
     * Resolves nullable timeout semantics:
     * - null timeout and no deadline: use the connection/server default;
     * - explicit 0.0: disable the timeout;
     * - positive timeout: one absolute deadline for the whole operation.
     */
    private function resolveDeadline(?float $timeout, ?int $deadline): ?int
    {
        if ($deadline !== null) {
            return $deadline;
        }

        if ($timeout === null) {
            return null;
        }

        if (!\is_finite($timeout) || $timeout < 0.0) {
            throw new InvalidArgumentException('Timeout must be a finite non-negative number');
        }

        if ($timeout === 0.0) {
            return null;
        }

        return \hrtime(true) + (int) ($timeout * 1_000_000_000);
    }

    private function fill(?int $deadline, ?float $timeout): bool
    {
        if ($deadline !== null) {
            $remaining = $deadline - \hrtime(true);

            if ($remaining <= 0) {
                throw new TimeoutException('Read timed out');
            }

            $readTimeout = $remaining / 1_000_000_000;
        } else {
            if ($timeout !== null && (!\is_finite($timeout) || $timeout < 0.0)) {
                throw new InvalidArgumentException('Timeout must be a finite non-negative number');
            }

            $readTimeout = $timeout;
        }

        $data = $this->connection->read($this->chunkSize, $readTimeout);

        if ($data === '') {
            $this->eof = true;

            return false;
        }

        if ($this->offset === 0) {
            if ($this->buffer === '') {
                $this->buffer = $data;
            } else {
                $this->buffer .= $data;
            }

            return true;
        }

        if ($this->offset >= \strlen($this->buffer)) {
            $this->buffer = $data;
            $this->offset = 0;

            return true;
        }

        $this->buffer = \substr($this->buffer, $this->offset) . $data;
        $this->offset = 0;

        return true;
    }

    /**
     * @param resource $target
     */
    private function writeAll(mixed $target, string $data): void
    {
        $offset = 0;
        $length = \strlen($data);

        while ($offset < $length) {
            $chunk = $offset === 0 ? $data : \substr($data, $offset);
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $written = @\fwrite($target, $chunk);

            if ($written === false || $written === 0) {
                throw new RuntimeException('Unable to write request body to temporary stream');
            }

            $offset += $written;
        }
    }
}
