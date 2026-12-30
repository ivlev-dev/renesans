<?php

declare(strict_types=1);

namespace Renesans\Http;

use InvalidArgumentException;
use Renesans\Http\Compression\CompressionOptions;

final class HttpServerOptions
{
    public function __construct(
        public readonly int $maxRequestLineBytes = 8192,
        public readonly int $maxHeaderBytes = 65536,
        public readonly int $maxHeaderCount = 100,
        public readonly int $maxBodyBytes = 16777216,
        public readonly float $keepAliveTimeout = 30.0,
        public readonly int $readChunkSize = 8192,
        public readonly bool $includeDateHeader = true,
        public readonly bool $http2Enabled = true,
        public readonly int $http2MaxConcurrentStreams = 100,
        public readonly int $http2MaxFrameSize = 16384,
        public readonly int $http2InitialWindowSize = 65535,
        public readonly CompressionOptions $compression = new CompressionOptions(),
        public readonly float $requestHeaderTimeout = 10.0,
        public readonly float $requestBodyTimeout = 30.0,
        public readonly int $maxLeadingEmptyLines = 8,
        public readonly int $maxMultipartFieldBytes = 1048576,
    ) {
        if ($this->maxRequestLineBytes < 1) {
            throw new InvalidArgumentException('Max request line bytes must be at least 1');
        }

        if ($this->maxHeaderBytes < 1) {
            throw new InvalidArgumentException('Max header bytes must be at least 1');
        }

        if ($this->maxHeaderCount < 1) {
            throw new InvalidArgumentException('Max header count must be at least 1');
        }

        if ($this->maxBodyBytes < 0) {
            throw new InvalidArgumentException('Max body bytes must not be negative');
        }

        if (!\is_finite($this->keepAliveTimeout) || $this->keepAliveTimeout < 0.0) {
            throw new InvalidArgumentException('Keep-alive timeout must be a finite non-negative number');
        }

        if (!\is_finite($this->requestHeaderTimeout) || $this->requestHeaderTimeout < 0.0) {
            throw new InvalidArgumentException('Request header timeout must be a finite non-negative number');
        }

        if (!\is_finite($this->requestBodyTimeout) || $this->requestBodyTimeout < 0.0) {
            throw new InvalidArgumentException('Request body timeout must be a finite non-negative number');
        }

        if ($this->maxLeadingEmptyLines < 0) {
            throw new InvalidArgumentException('Max leading empty lines must not be negative');
        }

        if ($this->maxMultipartFieldBytes < 0) {
            throw new InvalidArgumentException('Max multipart field bytes must not be negative');
        }

        if ($this->readChunkSize < 1) {
            throw new InvalidArgumentException('Read chunk size must be at least 1');
        }

        if ($this->http2MaxConcurrentStreams < 1) {
            throw new InvalidArgumentException('HTTP/2 max concurrent streams must be at least 1');
        }

        if ($this->http2MaxFrameSize < 16384 || $this->http2MaxFrameSize > 16777215) {
            throw new InvalidArgumentException('HTTP/2 max frame size must be in range 16384..16777215');
        }

        if ($this->http2InitialWindowSize < 0 || $this->http2InitialWindowSize > 0x7FFFFFFF) {
            throw new InvalidArgumentException('HTTP/2 initial window size must be in range 0..2147483647');
        }
    }
}
