<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Internal;

use Renesans\WebSocket\Exception\MessageTooBigException;
use Renesans\WebSocket\Exception\ProtocolException;
use Renesans\WebSocket\Opcode;

final class FrameParser
{
    /** @var array<int, Opcode> */
    private const OPCODES = [
        0x0 => Opcode::Continuation,
        0x1 => Opcode::Text,
        0x2 => Opcode::Binary,
        0x8 => Opcode::Close,
        0x9 => Opcode::Ping,
        0xA => Opcode::Pong,
    ];

    private string $buffer = '';

    private readonly bool $expectMasked;

    private readonly int $maxFrameBytes;

    public function __construct(bool $expectMasked, int $maxFrameBytes = 1_048_576)
    {
        if ($maxFrameBytes < 1) {
            throw new \InvalidArgumentException('Max frame bytes must be at least 1');
        }

        $this->expectMasked = $expectMasked;
        $this->maxFrameBytes = $maxFrameBytes;
    }

    public function getBufferedLength(): int
    {
        return \strlen($this->buffer);
    }

    /**
     * @return list<Frame>
     */
    public function push(string $data): array
    {
        if ($data !== '') {
            if ($this->buffer === '') {
                $this->buffer = $data;
            } else {
                $this->buffer .= $data;
            }
        }

        $frames = [];
        $offset = 0;
        $buffer = $this->buffer;
        $bufferLength = \strlen($buffer);

        while ($bufferLength - $offset >= 2) {
            $b0 = \ord($buffer[$offset]);
            $b1 = \ord($buffer[$offset + 1]);

            if (($b0 & 0x70) !== 0) {
                throw new ProtocolException('Reserved bits must be zero', 1002);
            }

            $opcodeValue = $b0 & 0x0F;
            $opcode = self::OPCODES[$opcodeValue] ?? null;

            if ($opcode === null) {
                throw new ProtocolException(\sprintf('Unknown opcode: %d', $opcodeValue), 1002);
            }

            $fin = ($b0 & 0x80) !== 0;
            $masked = ($b1 & 0x80) !== 0;
            $lengthCode = $b1 & 0x7F;

            if ($masked !== $this->expectMasked) {
                $message = $this->expectMasked
                    ? 'Client frames must be masked'
                    : 'Server frames must not be masked';

                throw new ProtocolException($message, 1002);
            }

            $headerLength = 2;
            $payloadLength = $lengthCode;

            if ($lengthCode === 126) {
                if ($bufferLength - $offset < 4) {
                    break;
                }

                $unpacked = \unpack('nlength', $buffer, $offset + 2);
                if ($unpacked === false) {
                    throw new ProtocolException('Failed to unpack payload length', 1002);
                }
                $payloadLength = $unpacked['length'];

                if ($payloadLength < 126) {
                    throw new ProtocolException('Non-minimal payload length encoding', 1002);
                }

                $headerLength = 4;
            } elseif ($lengthCode === 127) {
                if ($bufferLength - $offset < 10) {
                    break;
                }

                $unpacked = \unpack('Nhi/Nlo', $buffer, $offset + 2);
                if ($unpacked === false) {
                    throw new ProtocolException('Failed to unpack payload length', 1002);
                }
                $hi = $unpacked['hi'];
                $lo = $unpacked['lo'];

                if (($hi & 0x80000000) !== 0) {
                    throw new ProtocolException('Most significant bit of 64-bit length must be zero', 1002);
                }

                $payloadLength = $hi * 4294967296 + $lo;

                if ($payloadLength < 65536) {
                    throw new ProtocolException('Non-minimal payload length encoding', 1002);
                }

                if ($payloadLength > \PHP_INT_MAX) {
                    throw new ProtocolException('Invalid payload length', 1002);
                }

                $headerLength = 10;
            }

            if (($opcodeValue & 0x8) !== 0) {
                if (!$fin) {
                    throw new ProtocolException('Control frames must not be fragmented', 1002);
                }

                if ($payloadLength > 125) {
                    throw new ProtocolException('Control frame payload must not exceed 125 bytes', 1002);
                }
            }

            if ($payloadLength > $this->maxFrameBytes) {
                throw new MessageTooBigException(
                    \sprintf('Frame payload of %d bytes exceeds limit of %d bytes', $payloadLength, $this->maxFrameBytes),
                );
            }

            if ($masked) {
                $headerLength += 4;
            }

            if ($bufferLength - $offset < $headerLength) {
                break;
            }

            if ($payloadLength > 0 && $bufferLength - $offset - $headerLength < $payloadLength) {
                break;
            }

            if ($payloadLength === 0) {
                $payload = '';
            } else {
                $payload = \substr($buffer, $offset + $headerLength, $payloadLength);

                if ($masked) {
                    $maskKey = \substr($buffer, $offset + $headerLength - 4, 4);
                    $payload = FrameCodec::xorPayload($payload, $maskKey);
                }
            }

            $frames[] = new Frame($opcode, $payload, $fin);
            $offset += $headerLength + $payloadLength;
        }

        if ($offset > 0) {
            $this->buffer = $offset >= $bufferLength ? '' : \substr($buffer, $offset);
        }

        return $frames;
    }
}
