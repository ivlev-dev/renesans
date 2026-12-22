<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

/**
 * Incremental capsule decoder for a WebTransport session stream.
 *
 * Handles partial and coalesced capsules and bounds the buffered amount of
 * data declared by an untrusted peer. A single push may contain any number of
 * complete capsules; only the incomplete trailing capsule is retained.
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
        $detailed = $this->pushDetailed($data);
        $capsules = [];

        foreach ($detailed as $entry) {
            $capsules[] = $entry['capsule'];
        }

        return $capsules;
    }

    /**
     * Decodes all complete capsules and returns each capsule together with the
     * number of raw transport bytes it occupied (type + length + value).
     *
     * @return list<array{capsule: Capsule, bytes: int}>
     */
    public function pushDetailed(string $data): array
    {
        $buffer = $this->buffer === '' ? $data : $this->buffer . $data;

        if ($buffer === '') {
            return [];
        }

        $length = \strlen($buffer);
        $offset = 0;
        $capsules = [];

        try {
            while ($offset < $length) {
                $start = $offset;
                $capsule = CapsuleCodec::decodeFrom($buffer, $offset, $this->maxCapsuleSize);

                if ($capsule === null) {
                    $offset = $start;
                    break;
                }

                $capsules[] = [
                    'capsule' => $capsule,
                    'bytes' => $offset - $start,
                ];
            }
        } catch (Http3Exception $exception) {
            $this->buffer = '';

            throw $exception;
        }

        $remaining = $length - $offset;

        if ($remaining > $this->maxCapsuleSize + CapsuleCodec::MAX_HEADER_SIZE) {
            $this->buffer = '';

            throw new Http3Exception('Capsule buffer exceeds maximum allowed size');
        }

        $this->buffer = $remaining > 0 ? \substr($buffer, $offset) : '';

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
