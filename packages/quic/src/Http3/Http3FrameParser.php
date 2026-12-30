<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

/**
 * Incremental HTTP/3 frame parser for a single QUIC stream.
 */
final class Http3FrameParser
{
    public const int DEFAULT_MAX_FRAME_PAYLOAD_SIZE = 16_777_216;

    private int $stage = 0;

    private int $frameType = 0;

    private int $frameLength = 0;

    private string $header = '';

    private int $payloadRemaining = 0;

    /** @var list<string> */
    private array $payloadChunks = [];

    private int $bufferedBytes = 0;

    public function __construct(
        private readonly int $maxFramePayloadSize = self::DEFAULT_MAX_FRAME_PAYLOAD_SIZE,
    ) {
        if ($maxFramePayloadSize < 0) {
            throw new Http3Exception('HTTP/3 frame payload limit must not be negative');
        }
    }

    /**
     * @return list<Http3Frame>
     */
    public function push(string $data): array
    {
        $length = \strlen($data);

        if ($length === 0) {
            return [];
        }

        $frames = [];
        $offset = 0;

        while ($offset < $length) {
            if ($this->stage < 2) {
                $first = $this->header === '' ? \ord($data[$offset]) : \ord($this->header[0]);
                $width = 1 << ($first >> 6);

                if (\strlen($this->header) + ($length - $offset) < $width) {
                    $take = $length - $offset;
                    $this->header .= \substr($data, $offset, $take);
                    $this->bufferedBytes += $take;
                    $offset += $take;

                    break;
                }

                $headerBytes = $this->header;
                $storedHeaderLength = \strlen($headerBytes);

                if ($storedHeaderLength < $width) {
                    $take = $width - $storedHeaderLength;
                    $headerBytes .= \substr($data, $offset, $take);
                    $offset += $take;
                }

                $this->bufferedBytes -= $storedHeaderLength;
                $this->header = '';
                $value = $first & 0x3F;

                for ($index = 1; $index < $width; $index++) {
                    $value = ($value << 8) | \ord($headerBytes[$index]);
                }

                if ($this->stage === 0) {
                    $this->frameType = $value;
                    $this->stage = 1;

                    continue;
                }

                if ($value > $this->maxFramePayloadSize) {
                    throw new Http3Exception(\sprintf('HTTP/3 frame payload length %d exceeds limit %d', $value, $this->maxFramePayloadSize), 0, null, Http3ErrorCode::H3_EXCESSIVE_LOAD);
                }

                $this->frameLength = $value;
                $this->payloadRemaining = $value;
                $this->payloadChunks = [];
                $this->stage = 2;

                if ($value === 0) {
                    $frames[] = new Http3Frame($this->frameType, '');
                    $this->stage = 0;

                    continue;
                }

                continue;
            }

            $take = \min($this->payloadRemaining, $length - $offset);

            if ($take > 0) {
                $this->payloadChunks[] = \substr($data, $offset, $take);
                $this->bufferedBytes += $take;
                $offset += $take;
                $this->payloadRemaining -= $take;
            }

            if ($this->payloadRemaining > 0) {
                break;
            }

            $chunks = $this->payloadChunks;
            $this->payloadChunks = [];
            $this->bufferedBytes -= $this->frameLength;
            $payload = \count($chunks) === 1 ? $chunks[0] : \implode('', $chunks);
            $frames[] = new Http3Frame($this->frameType, $payload);
            $this->stage = 0;
        }

        return $frames;
    }

    public function bufferedBytes(): int
    {
        return $this->bufferedBytes;
    }

    public function hasIncompleteFrame(): bool
    {
        return $this->stage !== 0 || $this->header !== '';
    }
}
