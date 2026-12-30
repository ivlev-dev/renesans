<?php

declare(strict_types=1);

namespace Renesans\Database\Sqlite\Internal;

final class Protocol
{
    public const HEADER_SIZE = 4;

    public const MAX_FRAME_SIZE = 67_108_864;

    /**
     * @param array<string, mixed> $message
     */
    public static function encode(array $message): string
    {
        $payload = \serialize($message);
        $length = \strlen($payload);

        if ($length <= 0 || $length > self::MAX_FRAME_SIZE) {
            throw new ProtocolException('Invalid frame length: ' . $length);
        }

        return \pack('N', $length) . $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public static function decode(string $frame): array
    {
        $length = \strlen($frame);

        if ($length < self::HEADER_SIZE) {
            throw new ProtocolException('Frame is shorter than protocol header');
        }

        $header = \unpack('Nlength', $frame);

        if (!\is_array($header) || !isset($header['length'])) {
            throw new ProtocolException('Failed to decode protocol header');
        }

        $payloadLength = (int) $header['length'];

        if ($payloadLength <= 0 || $payloadLength > self::MAX_FRAME_SIZE) {
            throw new ProtocolException('Invalid frame length: ' . $payloadLength);
        }

        if ($length !== self::HEADER_SIZE + $payloadLength) {
            throw new ProtocolException('Frame length mismatch');
        }

        $payload = \substr($frame, self::HEADER_SIZE);
        // Cached payload may be corrupt or stale; failure is reported via false.
        $message = @\unserialize($payload, ['allowed_classes' => false]);

        if (!\is_array($message)) {
            throw new ProtocolException('Invalid frame payload');
        }

        /** @var array<string, mixed> $message */
        return $message;
    }

    /**
     * @return array{message: array<string, mixed>, remainder: string}|null
     */
    public static function tryParse(string $buffer): ?array
    {
        $bufferLength = \strlen($buffer);

        if ($bufferLength < self::HEADER_SIZE) {
            return null;
        }

        $header = \unpack('Nlength', $buffer);

        if (!\is_array($header) || !isset($header['length'])) {
            throw new ProtocolException('Failed to decode protocol header');
        }

        $payloadLength = (int) $header['length'];

        if ($payloadLength <= 0 || $payloadLength > self::MAX_FRAME_SIZE) {
            throw new ProtocolException('Invalid frame length: ' . $payloadLength);
        }

        $frameLength = self::HEADER_SIZE + $payloadLength;

        if ($bufferLength < $frameLength) {
            return null;
        }

        $payload = \substr($buffer, self::HEADER_SIZE, $payloadLength);
        // Cached payload may be corrupt or stale; failure is reported via false.
        $message = @\unserialize($payload, ['allowed_classes' => false]);

        if (!\is_array($message)) {
            throw new ProtocolException('Invalid frame payload');
        }

        return [
            'message' => $message,
            'remainder' => $bufferLength > $frameLength ? \substr($buffer, $frameLength) : '',
        ];
    }

    /**
     * @param resource $stream
     * @param array<string, mixed> $message
     */
    public static function writeBlocking(mixed $stream, array $message): bool
    {
        $frame = self::encode($message);
        $length = \strlen($frame);
        $offset = 0;

        while ($offset < $length) {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $written = @\fwrite($stream, $offset === 0 ? $frame : \substr($frame, $offset));

            if ($written === false || $written === 0) {
                return false;
            }

            $offset += $written;
        }

        return true;
    }

    /**
     * @param resource $stream
     * @return array<string, mixed>|null
     */
    public static function readBlocking(mixed $stream): ?array
    {
        $header = self::readExact($stream, self::HEADER_SIZE);

        if ($header === null) {
            return null;
        }

        $unpacked = \unpack('Nlength', $header);

        if (!\is_array($unpacked) || !isset($unpacked['length'])) {
            throw new ProtocolException('Failed to decode protocol header');
        }

        $payloadLength = (int) $unpacked['length'];

        if ($payloadLength <= 0 || $payloadLength > self::MAX_FRAME_SIZE) {
            throw new ProtocolException('Invalid frame length: ' . $payloadLength);
        }

        $payload = self::readExact($stream, $payloadLength);

        if ($payload === null) {
            return null;
        }

        // Cached payload may be corrupt or stale; failure is reported via false.
        $message = @\unserialize($payload, ['allowed_classes' => false]);

        if (!\is_array($message)) {
            throw new ProtocolException('Invalid frame payload');
        }

        /** @var array<string, mixed> $message */
        return $message;
    }

    /**
     * @param resource $stream
     */
    private static function readExact(mixed $stream, int $length): ?string
    {
        $buffer = '';

        while (\strlen($buffer) < $length) {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $chunk = @\fread($stream, max(1, $length - \strlen($buffer)));

            if ($chunk === false) {
                return null;
            }

            if ($chunk === '') {
                if (\feof($stream)) {
                    return null;
                }

                continue;
            }

            $buffer .= $chunk;
        }

        return $buffer;
    }
}
