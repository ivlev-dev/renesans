<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests\Support;

use Renesans\WebSocket\Exception\TimeoutException;
use Renesans\WebSocket\Internal\Frame;
use Renesans\WebSocket\Internal\FrameCodec;
use Renesans\WebSocket\Internal\FrameParser;
use Renesans\WebSocket\Internal\Io;

use function Renesans\Coroutine\streamIsEof;

final class RawClient
{
    /** @var resource|null */
    private mixed $stream;

    private string $buffer = '';

    /** @var list<Frame> */
    private array $frameQueue = [];

    private readonly FrameParser $frameParser;

    /**
     * @param resource $stream
     */
    public function __construct(mixed $stream)
    {
        if (!\is_resource($stream)) {
            throw new \InvalidArgumentException('Stream must be a resource');
        }

        $this->stream = $stream;
        \stream_set_blocking($this->stream, false);
        $this->frameParser = new FrameParser(false);
    }

    public function isClosed(): bool
    {
        return $this->stream === null || !\is_resource($this->stream);
    }

    public function close(): void
    {
        $stream = $this->stream;
        $this->stream = null;

        if (\is_resource($stream)) {
            @\fclose($stream);
        }
    }

    public function write(string $data): void
    {
        $deadline = \hrtime(true) + 3_000_000_000;
        $offset = 0;
        $total = \strlen($data);

        while ($offset < $total) {
            if ($this->stream === null || !\is_resource($this->stream)) {
                throw new \RuntimeException('Raw client stream is closed');
            }

            $written = @\fwrite($this->stream, \substr($data, $offset, 65536));

            if ($written === false) {
                throw new \RuntimeException('Raw client write failed');
            }

            if ($written > 0) {
                $offset += $written;

                continue;
            }

            if (\feof($this->stream)) {
                throw new \RuntimeException('Raw client connection closed while writing');
            }

            $remaining = ($deadline - \hrtime(true)) / 1_000_000_000;

            if ($remaining <= 0.0) {
                throw new TimeoutException('Raw client write timed out');
            }

            Io::await(false, $this->stream, $remaining, 'Raw client write timed out');
        }
    }

    public function writeFrame(
        \Renesans\WebSocket\Opcode|int $opcode,
        string $payload,
        bool $fin = true,
        bool $mask = true,
    ): void {
        $this->write(FrameCodec::encode($opcode, $payload, $fin, $mask));
    }

    /**
     * @param array<string, string|list<string>> $extraHeaders
     */
    public function sendHandshake(
        string $host,
        string $path = '/ws',
        ?string $key = null,
        array $extraHeaders = [],
        ?string $requestLine = null,
    ): void {
        $key ??= \base64_encode(\random_bytes(16));
        $requestLine ??= \sprintf('GET %s HTTP/1.1', $path);
        $request = $requestLine . "\r\n";
        $request .= 'Host: ' . $host . "\r\n";
        $request .= "Upgrade: websocket\r\n";
        $request .= "Connection: Upgrade\r\n";
        $request .= 'Sec-WebSocket-Key: ' . $key . "\r\n";
        $request .= "Sec-WebSocket-Version: 13\r\n";

        foreach ($extraHeaders as $name => $value) {
            if (\is_array($value)) {
                foreach ($value as $item) {
                    $request .= $name . ': ' . $item . "\r\n";
                }
            } else {
                $request .= $name . ': ' . $value . "\r\n";
            }
        }

        $this->write($request . "\r\n");
    }

    /**
     * @return array{status: int, reason: string, version: string, headers: array<string, list<string>>, body: string}
     */
    public function readHttpResponse(bool $readBody = true, float $timeout = 3.0): array
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);
        $position = null;

        while (true) {
            $position = \strpos($this->buffer, "\r\n\r\n");

            if ($position !== false) {
                break;
            }

            $this->fill($deadline);
        }

        $headerBlock = \substr($this->buffer, 0, $position);
        $this->buffer = \substr($this->buffer, $position + 4);
        $lines = \explode("\r\n", $headerBlock);
        $statusLine = \array_shift($lines);

        if (\preg_match('/^HTTP\/(\d+\.\d+)\s+(\d{3})(?:\s+(.*))?$/', (string) $statusLine, $matches) !== 1) {
            throw new \RuntimeException('Malformed HTTP response: ' . (string) $statusLine);
        }

        $headers = [];

        foreach ($lines as $line) {
            $colon = \strpos($line, ':');

            if ($colon === false) {
                throw new \RuntimeException('Malformed HTTP header: ' . $line);
            }

            $name = \strtolower(\trim(\substr($line, 0, $colon)));
            $value = \trim(\substr($line, $colon + 1));
            $headers[$name][] = $value;
        }

        $status = (int) $matches[2];
        $body = '';

        if ($readBody && $status !== 101) {
            if (isset($headers['content-length'][0])) {
                $length = (int) $headers['content-length'][0];

                while (\strlen($this->buffer) < $length) {
                    $this->fill($deadline);
                }

                $body = \substr($this->buffer, 0, $length);
                $this->buffer = \substr($this->buffer, $length);
            } else {
                $body = $this->buffer;
                $this->buffer = '';

                while (true) {
                    try {
                        $chunk = $this->readChunk($deadline);
                    } catch (TimeoutException) {
                        break;
                    }

                    if ($chunk === '') {
                        break;
                    }

                    $body .= $chunk;
                }
            }
        }

        return [
            'status' => $status,
            'reason' => $matches[3] ?? '',
            'version' => $matches[1],
            'headers' => $headers,
            'body' => $body,
        ];
    }

    public function readFrame(float $timeout = 3.0): Frame
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (true) {
            if ($this->frameQueue !== []) {
                return \array_shift($this->frameQueue);
            }

            if ($this->buffer !== '') {
                $chunk = $this->buffer;
                $this->buffer = '';

                foreach ($this->frameParser->push($chunk) as $frame) {
                    $this->frameQueue[] = $frame;
                }

                if ($this->frameQueue !== []) {
                    return \array_shift($this->frameQueue);
                }

                continue;
            }

            $chunk = $this->readChunk($deadline);

            if ($chunk === '') {
                throw new \RuntimeException('Connection closed before a frame was received');
            }

            foreach ($this->frameParser->push($chunk) as $frame) {
                $this->frameQueue[] = $frame;
            }
        }
    }

    public function readEof(float $timeout = 3.0): string
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);
        $result = $this->buffer;
        $this->buffer = '';

        while (true) {
            if ($this->stream === null || !\is_resource($this->stream)) {
                return $result;
            }

            $chunk = @\fread($this->stream, 65536);

            if ($chunk === false) {
                return $result;
            }

            if ($chunk !== '') {
                $result .= $chunk;

                continue;
            }

            if (streamIsEof($this->stream)) {
                $this->close();

                return $result;
            }

            $remaining = ($deadline - \hrtime(true)) / 1_000_000_000;

            if ($remaining <= 0.0) {
                throw new TimeoutException('Raw client read EOF timed out');
            }

            Io::await(true, $this->stream, $remaining, 'Raw client read EOF timed out');
        }
    }

    private function fill(?int $deadline = null): void
    {
        $chunk = $this->readChunk($deadline);
        $this->buffer .= $chunk;
    }

    private function readChunk(?int $deadline): string
    {
        while (true) {
            if ($this->stream === null || !\is_resource($this->stream)) {
                return '';
            }

            $chunk = @\fread($this->stream, 65536);

            if ($chunk === false) {
                return '';
            }

            if ($chunk !== '') {
                return $chunk;
            }

            if (streamIsEof($this->stream)) {
                $this->close();

                return '';
            }

            $wait = null;

            if ($deadline !== null) {
                $wait = ($deadline - \hrtime(true)) / 1_000_000_000;

                if ($wait <= 0.0) {
                    throw new TimeoutException('Raw client read timed out');
                }
            }

            Io::await(true, $this->stream, $wait, 'Raw client read timed out');
        }
    }
}
