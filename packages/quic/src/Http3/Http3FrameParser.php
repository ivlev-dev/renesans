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
            $typeInfo = self::tryReadVarInt($this->buffer, $offset, $length);

            if ($typeInfo === null) {
                break;
            }

            $lengthInfo = self::tryReadVarInt($this->buffer, $typeInfo['next'], $length);

            if ($lengthInfo === null) {
                break;
            }

            $payloadStart = $lengthInfo['next'];

            if ($payloadStart + $lengthInfo['value'] > $length) {
                break;
            }

            $frames[] = new Http3Frame(
                $typeInfo['value'],
                \substr($this->buffer, $payloadStart, $lengthInfo['value']),
            );
            $offset = $payloadStart + $lengthInfo['value'];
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

    /**
     * @return array{value: int, next: int}|null
     */
    private static function tryReadVarInt(string $buffer, int $offset, int $length): ?array
    {
        if ($offset >= $length) {
            return null;
        }

        $first = \ord($buffer[$offset]);
        $width = 1 << ($first >> 6);

        if ($offset + $width > $length) {
            return null;
        }

        $value = $first & 0x3F;

        for ($index = 1; $index < $width; $index++) {
            $value = ($value << 8) | \ord($buffer[$offset + $index]);
        }

        return ['value' => $value, 'next' => $offset + $width];
    }
}
