<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Internal;

use Renesans\WebSocket\Opcode;

final class FrameCodec
{
    private const MAX_CONTROL_PAYLOAD = 125;

    public static function encode(
        Opcode|int $opcode,
        string $payload,
        bool $fin = true,
        bool $mask = false,
        ?string $maskKey = null,
    ): string {
        if (\is_int($opcode)) {
            $resolved = Opcode::tryFrom($opcode);

            if ($resolved === null) {
                throw new \InvalidArgumentException(\sprintf('Unknown WebSocket opcode: %d', $opcode));
            }

            $opcode = $resolved;
        }

        $length = \strlen($payload);

        if ($opcode->isControl()) {
            if (!$fin) {
                throw new \InvalidArgumentException('Control frames must not be fragmented');
            }

            if ($length > self::MAX_CONTROL_PAYLOAD) {
                throw new \InvalidArgumentException('Control frame payload must not exceed 125 bytes');
            }
        }

        if ($maskKey !== null && \strlen($maskKey) !== 4) {
            throw new \InvalidArgumentException('Mask key must be exactly 4 bytes');
        }

        if ($mask && $maskKey === null) {
            $maskKey = \random_bytes(4);
        }

        $first = ($fin ? 0x80 : 0x00) | $opcode->value;
        $maskBit = $mask ? 0x80 : 0x00;

        if ($length <= 125) {
            $header = \pack('CC', $first, $maskBit | $length);
        } elseif ($length <= 0xFFFF) {
            $header = \pack('CCn', $first, $maskBit | 126, $length);
        } else {
            $header = \pack(
                'CCNN',
                $first,
                $maskBit | 127,
                ($length >> 32) & 0xFFFFFFFF,
                $length & 0xFFFFFFFF,
            );
        }

        if (!$mask) {
            return $header . $payload;
        }

        $key = $maskKey ?? \random_bytes(4);

        return $header . $key . self::xorPayload($payload, $key);
    }

    public static function xorPayload(string $payload, string $maskKey): string
    {
        $length = \strlen($payload);

        if ($length === 0) {
            return '';
        }

        if (\strlen($maskKey) !== 4) {
            throw new \InvalidArgumentException('Mask key must be exactly 4 bytes');
        }

        $blockSize = 65536;

        if ($length <= $blockSize) {
            return $payload ^ self::maskBlock($length, $maskKey);
        }

        $fullMask = \str_repeat($maskKey, $blockSize >> 2);
        $result = '';

        for ($offset = 0; $offset < $length; $offset += $blockSize) {
            $chunk = \substr($payload, $offset, $blockSize);
            $chunkLength = \strlen($chunk);

            if ($chunkLength === $blockSize) {
                $result .= $chunk ^ $fullMask;
            } else {
                $result .= $chunk ^ self::maskBlock($chunkLength, $maskKey);
            }
        }

        return $result;
    }

    private static function maskBlock(int $length, string $maskKey): string
    {
        $remainder = $length & 3;
        $mask = \str_repeat($maskKey, $length >> 2);

        if ($remainder !== 0) {
            $mask .= \substr($maskKey, 0, $remainder);
        }

        return $mask;
    }
}
