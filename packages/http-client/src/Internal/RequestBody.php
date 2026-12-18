<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Renesans\Http\Client\Exception\RequestException;
use Renesans\Http\Client\HttpClientOptions;

final class RequestBody
{
    private const int SOURCE_STREAM = 0;

    private const int SOURCE_ITERABLE = 1;

    private const int SOURCE_STRING = 2;

    private ?StreamInterface $stream = null;

    /** @var \Traversable<mixed, mixed>|null */
    private ?\Traversable $iterable = null;

    private ?string $stringData = null;

    private string $chunkBuffer = '';

    private int $stringOffset = 0;

    private ?int $startPosition = null;

    private ?int $length = null;

    private int $sourceType = self::SOURCE_STRING;

    private function __construct(
        private readonly RequestInterface $request,
    ) {
    }

    public static function empty(RequestInterface $request): self
    {
        $body = new self($request);
        $body->sourceType = self::SOURCE_STRING;
        $body->stringData = '';
        $body->length = 0;

        return $body;
    }

    public static function fromRequest(RequestInterface $request, HttpClientOptions $options): self
    {
        $body = new self($request);
        $stream = $request->getBody();

        if ($stream instanceof \Traversable) {
            $body->sourceType = self::SOURCE_ITERABLE;
            $body->iterable = $stream;
        } else {
            if (!$stream->isReadable()) {
                throw new RequestException('Request body stream is not readable', $request);
            }

            $body->sourceType = self::SOURCE_STREAM;
            $body->stream = $stream;

            if ($stream->isSeekable()) {
                try {
                    $body->startPosition = $stream->tell();
                } catch (\Throwable) {
                    $body->startPosition = null;
                }
            }

            $size = $stream->getSize();

            if ($size !== null && $body->startPosition !== null) {
                $body->length = max(0, $size - $body->startPosition);
            } elseif ($size !== null) {
                $body->length = max(0, $size);
            }
        }

        if ($options->bufferRequestBodies) {
            $buffer = '';

            while (true) {
                $chunk = $body->read(65536);

                if ($chunk === '') {
                    break;
                }

                $buffer .= $chunk;
            }

            $body->sourceType = self::SOURCE_STRING;
            $body->stream = null;
            $body->iterable = null;
            $body->stringData = $buffer;
            $body->stringOffset = 0;
            $body->length = strlen($buffer);
            $body->chunkBuffer = '';
        }

        return $body;
    }

    public function getLength(): ?int
    {
        return $this->length;
    }

    public function isRewindable(): bool
    {
        if ($this->sourceType === self::SOURCE_STRING) {
            return true;
        }

        if ($this->sourceType === self::SOURCE_STREAM && $this->stream !== null) {
            return $this->startPosition !== null && $this->stream->isSeekable();
        }

        return false;
    }

    public function rewind(): bool
    {
        if ($this->sourceType === self::SOURCE_STRING) {
            $this->stringOffset = 0;
            $this->chunkBuffer = '';

            return true;
        }

        if ($this->sourceType === self::SOURCE_STREAM && $this->stream !== null) {
            if ($this->startPosition === null || !$this->stream->isSeekable()) {
                return false;
            }

            try {
                $this->stream->seek($this->startPosition);
            } catch (\Throwable) {
                return false;
            }

            $this->chunkBuffer = '';

            return true;
        }

        return false;
    }

    public function read(int $maxBytes): string
    {
        if ($maxBytes <= 0) {
            return '';
        }

        if ($this->chunkBuffer !== '') {
            return $this->takeBuffer($maxBytes);
        }

        if ($this->sourceType === self::SOURCE_STRING) {
            $data = $this->stringData ?? '';
            $remaining = strlen($data) - $this->stringOffset;

            if ($remaining <= 0) {
                return '';
            }

            $take = min($maxBytes, $remaining);

            $chunk = $take === $remaining && $this->stringOffset === 0
                ? $data
                : substr($data, $this->stringOffset, $take);
            $this->stringOffset += $take;

            return $chunk;
        }

        if ($this->sourceType === self::SOURCE_STREAM && $this->stream !== null) {
            try {
                $chunk = $this->stream->read($maxBytes);
            } catch (\Throwable $error) {
                throw new RequestException('Failed to read request body: ' . $error->getMessage(), $this->request, $error);
            }

            if ($chunk === '') {
                return '';
            }

            if (strlen($chunk) > $maxBytes) {
                $this->chunkBuffer = substr($chunk, $maxBytes);

                return substr($chunk, 0, $maxBytes);
            }

            return $chunk;
        }

        if ($this->sourceType === self::SOURCE_ITERABLE && $this->iterable !== null) {
            while (true) {
                if (!$this->iterable instanceof \Iterator) {
                    $iterator = $this->iterable;

                    if ($iterator instanceof \IteratorAggregate) {
                        $iterator = $iterator->getIterator();
                    }

                    if ($iterator instanceof \IteratorAggregate) {
                        $iterator = $iterator->getIterator();
                    }

                    if (!$iterator instanceof \Iterator) {
                        return '';
                    }

                    $this->iterable = $iterator;
                }

                if (!$this->iterable->valid()) {
                    return '';
                }

                $value = $this->iterable->current();
                $this->iterable->next();

                if (is_string($value)) {
                    if ($value === '') {
                        continue;
                    }

                    if (strlen($value) > $maxBytes) {
                        $this->chunkBuffer = substr($value, $maxBytes);

                        return substr($value, 0, $maxBytes);
                    }

                    return $value;
                }

                if ($value instanceof \Stringable) {
                    $string = (string) $value;

                    if ($string === '') {
                        continue;
                    }

                    if (strlen($string) > $maxBytes) {
                        $this->chunkBuffer = substr($string, $maxBytes);

                        return substr($string, 0, $maxBytes);
                    }

                    return $string;
                }

                if ($value !== null) {
                    throw new RequestException('Request body iterator must yield strings', $this->request);
                }
            }
        }

        return '';
    }

    private function takeBuffer(int $maxBytes): string
    {
        $take = min($maxBytes, strlen($this->chunkBuffer));
        $chunk = substr($this->chunkBuffer, 0, $take);
        $this->chunkBuffer = substr($this->chunkBuffer, $take);

        return $chunk;
    }
}
