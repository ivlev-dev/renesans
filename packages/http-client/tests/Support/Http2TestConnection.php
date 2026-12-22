<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests\Support;

use Renesans\Coroutine\Mutex;
use Renesans\EventLoop\EventLoop;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameParser;
use Renesans\Http2\FrameType;
use Renesans\Http2\GoAway;
use Renesans\Http2\Hpack\HpackDecoder;
use Renesans\Http2\Hpack\HpackEncoder;
use Renesans\Http2\Ping;
use Renesans\Http2\RstStream;
use Renesans\Http2\Settings;
use Renesans\Http2\WindowUpdate;
use Renesans\Server\Connection;

final class Http2TestConnection
{
    public const string PREFACE = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";

    private readonly FrameParser $parser;

    private readonly HpackDecoder $decoder;

    private readonly HpackEncoder $encoder;

    private readonly Mutex $writeMutex;

    /** @var list<Frame> */
    private array $frames = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly EventLoop $loop,
    ) {
        $this->parser = new FrameParser(FrameCodec::DEFAULT_MAX_FRAME_SIZE);
        $this->decoder = new HpackDecoder();
        $this->encoder = new HpackEncoder();
        $this->writeMutex = new Mutex();
    }

    public function getLoop(): EventLoop
    {
        return $this->loop;
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

    public function readClientPreface(float $timeout = 2.0): string
    {
        return $this->connection->readExactly(strlen(self::PREFACE), $timeout);
    }

    public function sendSettings(Settings $settings = new Settings(enablePush: false)): void
    {
        $this->sendFrame($settings->toFrame());
    }

    public function sendSettingsAck(): void
    {
        $this->sendFrame(Frame::settings('', true));
    }

    public function sendPing(string $opaque = '', bool $ack = false): void
    {
        $this->sendFrame(Ping::encode($opaque, $ack));
    }

    public function sendGoAway(int $lastStreamId, ErrorCode|int $errorCode, string $debug = ''): void
    {
        $this->sendFrame(GoAway::encode($lastStreamId, $errorCode, $debug));
    }

    public function sendRstStream(int $streamId, ErrorCode|int $errorCode): void
    {
        $this->sendFrame(RstStream::encode($streamId, $errorCode));
    }

    public function sendWindowUpdate(int $streamId, int $increment): void
    {
        $this->sendFrame(WindowUpdate::encode($streamId, $increment));
    }

    public function sendFrame(Frame $frame, ?float $timeout = 2.0): void
    {
        $data = FrameCodec::encode($frame, FrameCodec::DEFAULT_MAX_FRAME_SIZE);
        $connection = $this->connection;
        $this->writeMutex->synchronized(static function () use ($connection, $data, $timeout): void {
            $connection->write($data, $timeout);
        });
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public function sendHeaders(
        int $streamId,
        array $headers,
        bool $endStream = false,
        bool $endHeaders = true,
    ): void {
        $connection = $this->connection;
        $encoder = $this->encoder;
        $mutex = $this->writeMutex;

        $mutex->synchronized(function () use ($connection, $encoder, $streamId, $headers, $endStream, $endHeaders): void {
            $block = $encoder->encode($headers);
            $max = FrameCodec::DEFAULT_MAX_FRAME_SIZE;
            $offset = 0;
            $total = strlen($block);
            $first = true;

            do {
                $chunk = substr($block, $offset, $max);
                $offset += strlen($chunk);
                $isLast = $offset >= $total;

                if ($first) {
                    $flags = ($endStream ? Flags::END_STREAM : 0)
                        | (($isLast && $endHeaders) ? Flags::END_HEADERS : 0);
                    $frame = Frame::headers($streamId, $chunk, $flags);
                    $first = false;
                } else {
                    $flags = ($isLast && $endHeaders) ? Flags::END_HEADERS : 0;
                    $frame = new Frame(FrameType::CONTINUATION->value, $flags, $streamId, $chunk);
                }

                $connection->write(FrameCodec::encode($frame, $max), 2.0);
            } while (!$isLast);
        });
    }

    public function sendData(int $streamId, string $data, bool $endStream = false): void
    {
        $this->sendFrame(Frame::data($streamId, $data, $endStream));
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public function sendPushPromise(
        int $parentStreamId,
        int $promisedStreamId,
        array $headers,
        bool $endHeaders = true,
    ): void {
        $connection = $this->connection;
        $encoder = $this->encoder;
        $mutex = $this->writeMutex;

        $mutex->synchronized(function () use (
            $connection,
            $encoder,
            $parentStreamId,
            $promisedStreamId,
            $headers,
            $endHeaders,
        ): void {
            $block = $encoder->encode($headers);
            $max = FrameCodec::DEFAULT_MAX_FRAME_SIZE;
            $maxFirst = $max - 4;
            $offset = 0;
            $total = strlen($block);
            $first = true;

            do {
                if ($first) {
                    $chunk = substr($block, $offset, $maxFirst);
                    $offset += strlen($chunk);
                    $isLast = $offset >= $total;
                    $flags = ($isLast && $endHeaders) ? Flags::END_HEADERS : 0;
                    $frame = new Frame(
                        FrameType::PUSH_PROMISE->value,
                        $flags,
                        $parentStreamId,
                        pack('N', $promisedStreamId) . $chunk,
                    );
                    $first = false;
                } else {
                    $chunk = substr($block, $offset, $max);
                    $offset += strlen($chunk);
                    $isLast = $offset >= $total;
                    $flags = ($isLast && $endHeaders) ? Flags::END_HEADERS : 0;
                    $frame = new Frame(FrameType::CONTINUATION->value, $flags, $parentStreamId, $chunk);
                }

                $connection->write(FrameCodec::encode($frame, $max), 2.0);
            } while (!$isLast);
        });
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public function sendRawPushPromise(
        int $parentStreamId,
        int $promisedStreamId,
        array $headers,
        int $flags = Flags::END_HEADERS,
    ): void {
        $block = $this->encoder->encode($headers);
        $this->sendFrame(new Frame(
            FrameType::PUSH_PROMISE->value,
            $flags,
            $parentStreamId,
            pack('N', $promisedStreamId) . $block,
        ));
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    public function sendResponse(
        int $streamId,
        int $status,
        array $headers,
        string $body = '',
        bool $endStream = true,
    ): void {
        $pairs = [[':status', (string) $status]];

        foreach ($headers as $name => $values) {
            if (is_string($values)) {
                $values = [$values];
            }

            foreach ($values as $value) {
                $pairs[] = [strtolower((string) $name), (string) $value];
            }
        }

        if ($body === '') {
            $this->sendHeaders($streamId, $pairs, $endStream);

            return;
        }

        $this->sendHeaders($streamId, $pairs, false);
        $offset = 0;
        $length = strlen($body);

        while ($offset < $length) {
            $chunk = substr($body, $offset, FrameCodec::DEFAULT_MAX_FRAME_SIZE);
            $offset += strlen($chunk);
            $this->sendData($streamId, $chunk, $endStream && $offset >= $length);
        }
    }

    public function readFrame(?float $timeout = 2.0): ?Frame
    {
        while ($this->frames === []) {
            try {
                $chunk = $this->connection->read(65536, $timeout);
            } catch (\Throwable) {
                return null;
            }

            if ($chunk === '') {
                return null;
            }

            foreach ($this->parser->push($chunk) as $frame) {
                $this->frames[] = $frame;
            }
        }

        return array_shift($this->frames);
    }

    public function handleControlFrame(Frame $frame): bool
    {
        if ($frame->is(FrameType::SETTINGS)) {
            if (!Settings::isAck($frame)) {
                $this->sendSettingsAck();
            }

            return true;
        }

        if ($frame->is(FrameType::PING)) {
            $ping = Ping::decode($frame);

            if (!$ping['ack']) {
                $this->sendPing($ping['opaqueData'], true);
            }

            return true;
        }

        return false;
    }

    /**
     * @return array{streamId: int, method: string, scheme: string, authority: string, path: string, headers: array<string, list<string>>, body: string}|null
     */
    public function readRequest(?float $timeout = 2.0): ?array
    {
        $streamId = null;
        $headers = [];
        $body = '';
        $endStream = false;

        while (!$endStream) {
            $frame = $this->readFrame($timeout);

            if ($frame === null) {
                return null;
            }

            if ($this->handleControlFrame($frame)) {
                continue;
            }

            if ($frame->is(FrameType::HEADERS)) {
                $streamId = $frame->streamId;
                $headers = $this->decodeHeaders($frame);
                $endStream = $frame->hasFlag(Flags::END_STREAM);
            } elseif ($frame->is(FrameType::DATA) && $streamId !== null && $frame->streamId === $streamId) {
                $body .= $this->extractDataPayload($frame);
                $endStream = $frame->hasFlag(Flags::END_STREAM);
            }
        }

        return $this->buildRequest($streamId, $headers, $body);
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public function decodeHeaders(Frame $frame): array
    {
        $payload = $this->extractHeaderPayload($frame);
        $endHeaders = $frame->hasFlag(Flags::END_HEADERS);
        $streamId = $frame->streamId;

        while (!$endHeaders) {
            $next = $this->readFrame(5.0);

            if ($next === null || !$next->is(FrameType::CONTINUATION) || $next->streamId !== $streamId) {
                return [];
            }

            $payload .= $next->payload;
            $endHeaders = $next->hasFlag(Flags::END_HEADERS);
        }

        return $this->decoder->decode($payload);
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @return array{streamId: int, method: string, scheme: string, authority: string, path: string, headers: array<string, list<string>>, body: string}
     */
    public function buildRequest(int $streamId, array $headers, string $body): array
    {
        $pseudo = [];
        $regular = [];

        foreach ($headers as $header) {
            if ($header[0][0] === ':') {
                $pseudo[$header[0]] = $header[1];
            } else {
                $regular[$header[0]][] = $header[1];
            }
        }

        return [
            'streamId' => $streamId,
            'method' => $pseudo[':method'] ?? '',
            'scheme' => $pseudo[':scheme'] ?? '',
            'authority' => $pseudo[':authority'] ?? '',
            'path' => $pseudo[':path'] ?? '',
            'headers' => $regular,
            'body' => $body,
        ];
    }

    public function extractHeaderPayload(Frame $frame): string
    {
        $payload = $frame->payload;

        if ($frame->hasFlag(Flags::PADDED)) {
            $padding = ord($payload[0]);
            $payload = substr($payload, 1);
            $payload = substr($payload, 0, strlen($payload) - $padding);
        }

        if ($frame->hasFlag(Flags::PRIORITY)) {
            $payload = substr($payload, 5);
        }

        return $payload;
    }

    public function extractDataPayload(Frame $frame): string
    {
        $payload = $frame->payload;

        if ($frame->hasFlag(Flags::PADDED)) {
            $padding = ord($payload[0]);
            $payload = substr($payload, 1, strlen($payload) - 1 - $padding);
        }

        return $payload;
    }
}
