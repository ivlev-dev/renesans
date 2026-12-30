<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3\Internal;

use Closure;
use Renesans\Quic\Http3\Http3ErrorCode;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\Http3\Http3Setting;
use Renesans\Quic\Http3\QPack;
use Renesans\Quic\Http3\QPackBlockedException;
use Renesans\Quic\Http3\QPackDecoder;
use Renesans\Quic\Http3\QPackEncoder;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\VarInt;

/**
 * QPACK encoder/decoder state and unidirectional QPACK stream lifecycle.
 *
 * @internal
 */
final class Http3QpackController
{
    private const int MAX_BLOCKED_HEADER_BLOCKS = 1024;
    private const int MAX_BLOCKED_HEADER_BYTES = 1_048_576;

    private ?QPackEncoder $encoder = null;

    private ?QPackDecoder $decoder = null;

    private ?int $encoderStreamId = null;

    private ?int $decoderStreamId = null;

    /** @var array<int, array{payload: string, kind: string, pushId: ?int}> Stream ID => blocked section. */
    private array $blockedHeaderBlocks = [];

    private int $blockedHeaderBytes = 0;

    /**
     * @param Closure(int): void $markStreamIgnored
     */
    public function __construct(
        private readonly QuicConnection $quic,
        private readonly int $localMaxTableCapacity,
        private readonly Closure $markStreamIgnored,
        private readonly int $localMaxBlockedStreams = 0,
    ) {
        if ($localMaxBlockedStreams < 0) {
            throw new Http3Exception('QPACK max blocked streams must not be negative');
        }
    }

    public function setPeerMaxTableCapacity(int $capacity): void
    {
        $this->encoder?->setMaxTableCapacity($capacity);
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     * @param array<int, int> $peerSettings
     */
    public function encodeHeaderSection(array $pairs, array $peerSettings, ?int $streamId = null): string
    {
        $capacity = $peerSettings[Http3Setting::QPACK_MAX_TABLE_CAPACITY] ?? 0;

        if ($this->encoder === null && $capacity === 0) {
            return QPack::encode($pairs, false);
        }

        $blocked = $peerSettings[Http3Setting::QPACK_BLOCKED_STREAMS] ?? 0;
        $block = $this->encoder($capacity, $blocked)->encode($pairs, $streamId);
        $this->flushEncoderInstructions();

        return $block;
    }

    /**
     * @return list<array{0: string, 1: string}>|null
     */
    public function decodeHeaderSection(
        int $streamId,
        string $payload,
        string $kind = 'headers',
        ?int $pushId = null,
    ): ?array {
        $decoder = $this->decoder();

        try {
            $headers = $decoder->decode($payload, $streamId);
        } catch (QPackBlockedException) {
            if (!isset($this->blockedHeaderBlocks[$streamId])) {
                if (\count($this->blockedHeaderBlocks) >= self::MAX_BLOCKED_HEADER_BLOCKS
                    || $this->blockedHeaderBytes + \strlen($payload) > self::MAX_BLOCKED_HEADER_BYTES
                ) {
                    throw new Http3Exception('QPACK blocked section buffer limit exceeded', 0, null, Http3ErrorCode::QPACK_DECOMPRESSION_FAILED, $streamId);
                }
            } else {
                $this->blockedHeaderBytes -= \strlen($this->blockedHeaderBlocks[$streamId]['payload']);
            }

            $this->blockedHeaderBlocks[$streamId] = [
                'payload' => $payload,
                'kind' => $kind,
                'pushId' => $pushId,
            ];
            $this->blockedHeaderBytes += \strlen($payload);
            $this->flushDecoderInstructions();

            return null;
        }

        if (isset($this->blockedHeaderBlocks[$streamId])) {
            $this->blockedHeaderBytes -= \strlen($this->blockedHeaderBlocks[$streamId]['payload']);
            unset($this->blockedHeaderBlocks[$streamId]);
        }
        $this->flushDecoderInstructions();

        return $headers;
    }

    /**
     * @param array<int, int> $peerSettings
     */
    public function feedDecoderStream(string $data, array $peerSettings): void
    {
        $capacity = $peerSettings[Http3Setting::QPACK_MAX_TABLE_CAPACITY] ?? 0;
        $blocked = $peerSettings[Http3Setting::QPACK_BLOCKED_STREAMS] ?? 0;
        $this->encoder($capacity, $blocked)->feedDecoderStream($data);
    }

    /**
     * @return list<array{streamId: int, headers: list<array{0: string, 1: string}>, kind: string, pushId: ?int}>
     */
    public function feedEncoderStream(string $data): array
    {
        $decoder = $this->decoder();
        $decoder->feedEncoderStream($data);
        $this->flushDecoderInstructions();
        $resumed = [];

        foreach ($decoder->resumeBlocked() as $entry) {
            $streamId = $entry['streamId'];
            $blocked = $this->blockedHeaderBlocks[$streamId] ?? null;

            if ($blocked === null) {
                continue;
            }

            $this->blockedHeaderBytes -= \strlen($blocked['payload']);
            unset($this->blockedHeaderBlocks[$streamId]);
            $resumed[] = [
                'streamId' => $streamId,
                'headers' => $entry['headers'],
                'kind' => $blocked['kind'],
                'pushId' => $blocked['pushId'],
            ];
        }

        $this->flushDecoderInstructions();

        return $resumed;
    }

    public function cancelStream(int $streamId): void
    {
        if (isset($this->blockedHeaderBlocks[$streamId])) {
            $this->blockedHeaderBytes -= \strlen($this->blockedHeaderBlocks[$streamId]['payload']);
            unset($this->blockedHeaderBlocks[$streamId]);
        }

        if ($this->decoder === null) {
            return;
        }

        $this->decoder->cancelStream($streamId);
        $this->flushDecoderInstructions();
    }

    public function blockedHeaderBlockCount(): int
    {
        return \count($this->blockedHeaderBlocks);
    }

    private function encoder(int $capacity, int $blockedStreams): QPackEncoder
    {
        if ($this->encoder === null) {
            $this->encoder = new QPackEncoder($capacity, true, $blockedStreams);
        }

        return $this->encoder;
    }

    private function decoder(): QPackDecoder
    {
        if ($this->decoder === null) {
            $this->decoder = new QPackDecoder($this->localMaxTableCapacity, $this->localMaxBlockedStreams);
        }

        return $this->decoder;
    }

    private function flushEncoderInstructions(): void
    {
        if ($this->encoder === null || !$this->encoder->hasPendingEncoderInstructions()) {
            return;
        }

        $instructions = $this->encoder->takeEncoderInstructions();

        $encoderStreamId = $this->encoderStreamId;

        if ($encoderStreamId === null) {
            $encoderStreamId = $this->quic->openUnidirectionalStream();
            $this->encoderStreamId = $encoderStreamId;
            ($this->markStreamIgnored)($encoderStreamId);
            $this->quic->setStreamPriority($encoderStreamId, 0, false);
            $this->quic->writeStream($encoderStreamId, VarInt::encode(0x02), false);
        }

        $this->quic->writeStream($encoderStreamId, $instructions, false);
    }

    private function flushDecoderInstructions(): void
    {
        if ($this->decoder === null || !$this->decoder->hasPendingDecoderInstructions()) {
            return;
        }

        $instructions = $this->decoder->takeDecoderInstructions();

        $decoderStreamId = $this->decoderStreamId;

        if ($decoderStreamId === null) {
            $decoderStreamId = $this->quic->openUnidirectionalStream();
            $this->decoderStreamId = $decoderStreamId;
            ($this->markStreamIgnored)($decoderStreamId);
            $this->quic->setStreamPriority($decoderStreamId, 0, false);
            $this->quic->writeStream($decoderStreamId, VarInt::encode(0x03), false);
        }

        $this->quic->writeStream($decoderStreamId, $instructions, false);
    }
}
