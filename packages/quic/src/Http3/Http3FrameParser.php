<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

/**
 * Incremental HTTP/3 frame parser for a single QUIC stream.
 */
final class Http3FrameParser
{
    private string $buffer = '';

    /**
     * @return list<Http3Frame>
     */
    public function push(string $data): array
    {
        $this->buffer .= $data;
        $frames = [];
        $offset = 0;
        $length = \strlen($this->buffer);

        while (true) {
            $next = 0;
            $type = self::readVarInt($this->buffer, $offset, $length, $next);

            if ($type === null) {
                break;
            }

            $payloadStart = $next;
            $lengthValue = self::readVarInt($this->buffer, $next, $length, $payloadStart);

            if ($lengthValue === null || $payloadStart + $lengthValue > $length) {
                break;
            }

            $frames[] = new Http3Frame(
                $type,
                \substr($this->buffer, $payloadStart, $lengthValue),
            );
            $offset = $payloadStart + $lengthValue;
        }

        if ($offset > 0) {
            $this->buffer = \substr($this->buffer, $offset);
        }

        return $frames;
    }

    public function bufferedBytes(): int
    {
        return \strlen($this->buffer);
    }

    private static function readVarInt(string $buffer, int $offset, int $length, int &$next): ?int
    {
        if ($offset >= $length) {
            return null;
        }

        $first = \ord($buffer[$offset]);
        $width = 1 << ($first >> 6);
        $next = $offset + $width;

        if ($next > $length) {
            return null;
        }

        $value = $first & 0x3F;

        for ($index = $offset + 1; $index < $next; $index++) {
            $value = ($value << 8) | \ord($buffer[$index]);
        }

        return $value;
    }
}
