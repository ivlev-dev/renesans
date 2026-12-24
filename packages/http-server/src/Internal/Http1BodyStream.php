<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class Http1BodyStream implements StreamInterface
{
    private bool $eof = false;

    private bool $closed = false;

    private bool $complete = false;

    private int $chunkRemaining = 0;

    private bool $chunkNeedTerminator = false;

    private bool $chunked;

    private ?int $remainingLength;

    private ?int $totalLength;

    private int $totalDeclaredBytes = 0;

    private int $bodyBytesRead = 0;

    public function __construct(
        private readonly ConnectionReader $reader,
        bool $chunked,
        ?int $contentLength,
        private readonly int $maxBodyBytes,
        private readonly ?int $deadline = null,
    ) {
        $this->chunked = $chunked;
        $this->remainingLength = $chunked ? null : $contentLength;
        $this->totalLength = $chunked ? null : $contentLength;

        if (!$chunked && ($contentLength === null || $contentLength === 0)) {
            $this->eof = true;
            $this->complete = true;
        }
    }

    public function __toString(): string
    {
        return $this->getContents();
    }

    public function close(): void
    {
        $this->closed = true;
        $this->eof = true;
    }

    public function detach()
    {
        $this->close();

        return null;
    }

    public function getSize(): ?int
    {
        return $this->totalLength;
    }

    public function tell(): int
    {
        return $this->bodyBytesRead;
    }

    public function eof(): bool
    {
        return $this->eof || $this->closed;
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = \SEEK_SET): void
    {
        throw new RuntimeException('Streaming request body is not seekable');
    }

    public function rewind(): void
    {
        throw new RuntimeException('Streaming request body is not seekable');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('Streaming request body is not writable');
    }

    public function isReadable(): bool
    {
        return !$this->closed;
    }

    public function read(int $length): string
    {
        if ($this->closed) {
            throw new RuntimeException('Streaming request body is closed');
        }

        if ($length < 0) {
            throw new \InvalidArgumentException('Length must be non-negative');
        }

        if ($length === 0 || $this->eof) {
            return '';
        }

        if (!$this->chunked) {
            $remaining = $this->remainingLength ?? 0;

            if ($remaining <= 0) {
                $this->eof = true;
                $this->complete = true;

                return '';
            }

            $take = \min($length, $remaining);
            $chunk = $this->reader->readUpTo($take, 0.0, $this->deadline);

            if ($chunk === '') {
                throw new HttpException(400, 'Unexpected end of request body');
            }

            $chunkLength = \strlen($chunk);
            $this->remainingLength = $remaining - $chunkLength;
            $this->bodyBytesRead += $chunkLength;

            if ($this->remainingLength <= 0) {
                $this->eof = true;
                $this->complete = true;
            }

            return $chunk;
        }

        return $this->readChunked($length);
    }

    public function getContents(): string
    {
        if ($this->closed) {
            throw new RuntimeException('Streaming request body is closed');
        }

        if (!$this->chunked && $this->remainingLength !== null) {
            $contents = '';

            while ($this->remainingLength > 0) {
                $chunk = $this->reader->readUpTo($this->remainingLength, 0.0, $this->deadline);

                if ($chunk === '') {
                    throw new HttpException(400, 'Unexpected end of request body');
                }

                $length = \strlen($chunk);
                $this->remainingLength -= $length;
                $this->bodyBytesRead += $length;
                $contents .= $chunk;
            }

            $this->eof = true;
            $this->complete = true;

            return $contents;
        }

        $contents = '';

        while (true) {
            $chunk = $this->read(65536);

            if ($chunk === '') {
                break;
            }

            $contents .= $chunk;
        }

        return $contents;
    }

    public function getMetadata(?string $key = null)
    {
        $meta = [
            'timed_out' => false,
            'blocked' => true,
            'eof' => $this->eof,
            'unread_bytes' => 0,
            'seekable' => false,
            'stream_type' => 'socket',
            'mode' => 'rb',
        ];

        return $key === null ? $meta : ($meta[$key] ?? null);
    }

    public function isEof(): bool
    {
        return $this->eof;
    }

    public function isComplete(): bool
    {
        return $this->complete;
    }

    public function drain(): void
    {
        if (!$this->chunked && !$this->eof && !$this->closed && $this->remainingLength !== null) {
            if ($this->remainingLength > 0) {
                while (true) {
                    $chunk = $this->reader->readUpTo($this->remainingLength, 0.0, $this->deadline);

                    if ($chunk === '') {
                        throw new HttpException(400, 'Unexpected end of request body');
                    }

                    $length = \strlen($chunk);
                    $this->remainingLength -= $length;
                    $this->bodyBytesRead += $length;

                    if ($this->remainingLength <= 0) {
                        break;
                    }
                }
            }

            $this->eof = true;
            $this->complete = true;

            return;
        }

        while (!$this->eof && !$this->closed) {
            $chunk = $this->read(65536);

            if ($chunk === '') {
                break;
            }
        }
    }

    private function readChunked(int $length): string
    {
        if ($this->chunkRemaining === 0) {
            if ($this->chunkNeedTerminator) {
                $terminator = $this->reader->readExact(2, 0.0, $this->deadline);

                if ($terminator !== "\r\n") {
                    throw new HttpException(400, 'Invalid chunk terminator');
                }

                $this->chunkNeedTerminator = false;
            }

            if (!$this->readChunkSize()) {
                return '';
            }
        }

        $take = \min($length, $this->chunkRemaining);
        $chunk = $this->reader->readUpTo($take, 0.0, $this->deadline);

        if ($chunk === '') {
            throw new HttpException(400, 'Unexpected end of chunked body');
        }

        $chunkLength = \strlen($chunk);
        $this->chunkRemaining -= $chunkLength;
        $this->bodyBytesRead += $chunkLength;

        if ($this->chunkRemaining === 0) {
            $this->chunkNeedTerminator = true;
        }

        return $chunk;
    }

    private function readChunkSize(): bool
    {
        $line = $this->reader->readLine(8192, 400, 0.0, $this->deadline);

        if ($line === null) {
            throw new HttpException(400, 'Unexpected end of chunked body');
        }

        $semicolon = \strpos($line, ';');

        if ($semicolon !== false) {
            $line = \substr($line, 0, $semicolon);
        }

        $sizeToken = \trim($line, " \t");

        if ($sizeToken === '' || !\ctype_xdigit($sizeToken)) {
            throw new HttpException(400, 'Invalid chunk size');
        }

        $digits = \ltrim($sizeToken, '0');

        if ($digits === '') {
            $digits = '0';
        }

        if (\strlen($digits) > 15) {
            throw new HttpException(413);
        }

        $size = (int) \hexdec($digits);

        if ($size === 0) {
            $this->readTrailers();
            $this->eof = true;
            $this->complete = true;

            return false;
        }

        if ($size > $this->maxBodyBytes - $this->totalDeclaredBytes) {
            throw new HttpException(413);
        }

        $this->totalDeclaredBytes += $size;
        $this->chunkRemaining = $size;

        return true;
    }

    private function readTrailers(): void
    {
        $bytes = 0;

        while (true) {
            $line = $this->reader->readLine(8192, 431, 0.0, $this->deadline);

            if ($line === null) {
                throw new HttpException(400, 'Unexpected end of chunked body');
            }

            if ($line === '') {
                return;
            }

            $bytes += \strlen($line) + 2;

            if ($bytes > 65536) {
                throw new HttpException(431);
            }

            $colon = \strpos($line, ':');

            if ($colon === false) {
                throw new HttpException(400, 'Invalid trailer header');
            }

            $name = \substr($line, 0, $colon);

            if ($name === '' || \strspn($name, "!#$%&'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz") !== \strlen($name)) {
                throw new HttpException(400, 'Invalid trailer header name');
            }
        }
    }
}
