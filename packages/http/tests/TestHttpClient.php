<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use RuntimeException;

use function Renesans\Coroutine\awaitReadable;
use function Renesans\Coroutine\awaitWritable;

final class TestHttpClient
{
    /** @var resource */
    private mixed $stream;

    private string $buffer = '';

    private bool $closed = false;

    /**
     * @param resource $stream
     */
    public function __construct(mixed $stream)
    {
        if (!\is_resource($stream)) {
            throw new RuntimeException('Client stream must be a resource');
        }

        $this->stream = $stream;
        \stream_set_blocking($this->stream, false);
    }

    public function write(string $data): void
    {
        $offset = 0;
        $total = \strlen($data);

        while ($offset < $total) {
            $written = @\fwrite($this->stream, \substr($data, $offset, 65536));

            if ($written === false) {
                throw new RuntimeException('Client write failed');
            }

            if ($written > 0) {
                $offset += $written;

                continue;
            }

            if (\feof($this->stream)) {
                throw new RuntimeException('Connection closed while writing');
            }

            awaitWritable($this->stream);
        }
    }

    public function readBytes(int $length): string
    {
        $result = '';

        while (\strlen($result) < $length) {
            if ($this->buffer !== '') {
                $take = \min(\strlen($this->buffer), $length - \strlen($result));
                $result .= \substr($this->buffer, 0, $take);
                $this->buffer = \substr($this->buffer, $take);

                continue;
            }

            $this->fill();

            if ($this->buffer === '') {
                throw new RuntimeException('Connection closed before reading requested bytes');
            }
        }

        return $result;
    }

    public function readLine(): string
    {
        while (true) {
            $position = \strpos($this->buffer, "\n");

            if ($position !== false) {
                $line = \substr($this->buffer, 0, $position + 1);
                $this->buffer = \substr($this->buffer, $position + 1);

                return $line;
            }

            $this->fill();

            if ($this->buffer === '' && \feof($this->stream)) {
                throw new RuntimeException('Connection closed while reading line');
            }
        }
    }

    public function readUntil(string $delimiter): string
    {
        while (true) {
            $position = \strpos($this->buffer, $delimiter);

            if ($position !== false) {
                $end = $position + \strlen($delimiter);
                $result = \substr($this->buffer, 0, $end);
                $this->buffer = \substr($this->buffer, $end);

                return $result;
            }

            $this->fill();

            if ($this->buffer === '' && \feof($this->stream)) {
                throw new RuntimeException('Connection closed before delimiter was received');
            }
        }
    }

    public function readUntilEof(): string
    {
        $result = '';

        while (true) {
            if ($this->buffer !== '') {
                $result .= $this->buffer;
                $this->buffer = '';
            }

            if (\feof($this->stream)) {
                return $result;
            }

            $chunk = @\fread($this->stream, 65536);

            if ($chunk === false) {
                throw new RuntimeException('Client read failed');
            }

            if ($chunk !== '') {
                $result .= $chunk;

                continue;
            }

            if (\feof($this->stream)) {
                return $result;
            }

            awaitReadable($this->stream);
        }
    }

    public function readResponse(bool $omitBody = false): TestResponse
    {
        $head = $this->readUntil("\r\n\r\n");
        $lines = \explode("\r\n", \substr($head, 0, -4));
        $statusLine = \array_shift($lines);

        if (\preg_match('/^HTTP\/(\d+\.\d+) (\d{3})(?: (.*))?$/D', (string) $statusLine, $matches) !== 1) {
            throw new RuntimeException('Malformed status line: ' . (string) $statusLine);
        }

        $protocolVersion = 'HTTP/' . $matches[1];
        $status = (int) $matches[2];
        $reason = $matches[3] ?? '';
        $headers = [];

        foreach ($lines as $line) {
            $colon = \strpos($line, ':');

            if ($colon === false) {
                throw new RuntimeException('Malformed response header: ' . $line);
            }

            $name = \strtolower(\trim(\substr($line, 0, $colon)));
            $value = \trim(\substr($line, $colon + 1));
            $headers[$name][] = $value;
        }

        $body = '';
        $noBodyStatus = ($status >= 100 && $status < 200) || $status === 204 || $status === 304;

        if (!$noBodyStatus && !$omitBody) {
            $transferEncoding = \strtolower(\implode(',', $headers['transfer-encoding'] ?? []));

            if (\str_contains($transferEncoding, 'chunked')) {
                $body = $this->readChunkedBody();
            } elseif (isset($headers['content-length'][0])) {
                $body = $this->readBytes((int) $headers['content-length'][0]);
            } else {
                $body = $this->readUntilEof();
            }
        }

        return new TestResponse($protocolVersion, $status, $reason, $headers, $body);
    }

    public function close(): void
    {
        if (!$this->closed) {
            $this->closed = true;

            if (\is_resource($this->stream)) {
                @\fclose($this->stream);
            }
        }
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    private function readChunkedBody(): string
    {
        $body = '';

        while (true) {
            $line = \rtrim($this->readLine(), "\r\n");
            $semicolon = \strpos($line, ';');

            if ($semicolon !== false) {
                $line = \substr($line, 0, $semicolon);
            }

            $sizeToken = \trim($line);

            if ($sizeToken === '' || \preg_match('/^[0-9A-Fa-f]+$/D', $sizeToken) !== 1) {
                throw new RuntimeException('Invalid chunk size in response: ' . $sizeToken);
            }

            $size = (int) \hexdec($sizeToken);

            if ($size === 0) {
                while (true) {
                    $trailer = \rtrim($this->readLine(), "\r\n");

                    if ($trailer === '') {
                        break;
                    }
                }

                break;
            }

            $body .= $this->readBytes($size);
            $terminator = $this->readBytes(2);

            if ($terminator !== "\r\n") {
                throw new RuntimeException('Invalid chunk terminator in response');
            }
        }

        return $body;
    }

    private function fill(): void
    {
        while (true) {
            $chunk = @\fread($this->stream, 65536);

            if ($chunk === false) {
                throw new RuntimeException('Client read failed');
            }

            if ($chunk !== '') {
                $this->buffer .= $chunk;

                return;
            }

            if (\feof($this->stream)) {
                return;
            }

            awaitReadable($this->stream);
        }
    }
}
