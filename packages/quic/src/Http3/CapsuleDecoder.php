<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

/**
 * Incremental capsule decoder for a WebTransport session stream.
 *
 * Handles partial and coalesced capsules and bounds the buffered amount of
 * data declared by an untrusted peer.
 */
final class CapsuleDecoder
{
    private string $buffer = '';

    public function __construct(
        private readonly int $maxCapsuleSize = CapsuleCodec::MAX_CAPSULE_SIZE,
    ) {
        if ($maxCapsuleSize < 0) {
            throw new Http3Exception('Capsule size limit must not be negative');
        }
    }

    public function maxCapsuleSize(): int
    {
        return $this->maxCapsuleSize;
    }

    /**
     * @return list<Capsule>
     */
    public function push(string $data): array
    {
        if ($this->buffer === '') {
            if ($data === '') {
                return [];
            }

            $buffer = $data;
        } else {
            $buffer = $this->buffer . $data;
        }

        $length = \strlen($buffer);

        if ($length > $this->maxCapsuleSize + CapsuleCodec::MAX_HEADER_SIZE) {
            $this->buffer = '';

            throw new Http3Exception('Capsule buffer exceeds maximum allowed size');
        }

        $capsules = [];
        $offset = 0;

        try {
            while (($capsule = CapsuleCodec::decodeFrom($buffer, $offset, $this->maxCapsuleSize)) !== null) {
                $capsules[] = $capsule;
            }
        } catch (Http3Exception $exception) {
            $this->buffer = '';

            throw $exception;
        }

        if ($offset >= $length) {
            $this->buffer = '';
        } elseif ($offset > 0) {
            $this->buffer = \substr($buffer, $offset);
        } else {
            $this->buffer = $buffer;
        }

        return $capsules;
    }

    public function bufferedBytes(): int
    {
        return \strlen($this->buffer);
    }

    public function reset(): void
    {
        $this->buffer = '';
    }
}
