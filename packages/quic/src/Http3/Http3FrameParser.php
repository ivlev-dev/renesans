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
        if ($this->buffer === '') {
            if ($data === '') {
                return [];
            }

            $buffer = $data;
        } else {
            $buffer = $this->buffer . $data;
        }

        $frames = [];
        $offset = 0;
        $length = \strlen($buffer);

        while (true) {
            if ($offset >= $length) {
                break;
            }

            $first = \ord($buffer[$offset]);
            $width = 1 << ($first >> 6);
            $next = $offset + $width;

            if ($next > $length) {
                break;
            }

            $type = $first & 0x3F;

            for ($index = $offset + 1; $index < $next; $index++) {
                $type = ($type << 8) | \ord($buffer[$index]);
            }

            if ($next >= $length) {
                break;
            }

            $first = \ord($buffer[$next]);
            $width = 1 << ($first >> 6);
            $payloadStart = $next + $width;

            if ($payloadStart > $length) {
                break;
            }

            $lengthValue = $first & 0x3F;

            for ($index = $next + 1; $index < $payloadStart; $index++) {
                $lengthValue = ($lengthValue << 8) | \ord($buffer[$index]);
            }

            $frameEnd = $payloadStart + $lengthValue;

            if ($frameEnd > $length) {
                break;
            }

            $frames[] = new Http3Frame(
                $type,
                $lengthValue === 0 ? '' : \substr($buffer, $payloadStart, $lengthValue),
            );
            $offset = $frameEnd;
        }

        if ($offset >= $length) {
            $this->buffer = '';
        } elseif ($offset > 0) {
            $this->buffer = \substr($buffer, $offset);
        } else {
            $this->buffer = $buffer;
        }

        return $frames;
    }

    public function bufferedBytes(): int
    {
        return \strlen($this->buffer);
    }
}
