<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Bson;

use Renesans\MongoDb\Exception\MongoException;

final class ObjectId
{
    private const BYTE_LENGTH = 12;

    private const HEX_LENGTH = 24;

    private static int $counter = 0;

    private static bool $counterInitialized = false;

    private readonly string $bytes;

    public function __construct(string $bytes)
    {
        if (\strlen($bytes) !== self::BYTE_LENGTH) {
            throw new MongoException('ObjectId must be exactly 12 bytes');
        }

        $this->bytes = $bytes;
    }

    public static function generate(): self
    {
        if (!self::$counterInitialized) {
            $seed = \unpack('N', \random_bytes(3) . "\x00");
            self::$counter = \is_array($seed) ? ($seed[1] ?? 0) & 0xFFFFFF : 0;
            self::$counterInitialized = true;
        }

        $counter = (self::$counter + 1) & 0xFFFFFF;
        self::$counter = $counter;

        $timestamp = \pack('N', \time());
        $random = \random_bytes(5);
        $counterBytes = \chr(($counter >> 16) & 0xFF) . \chr(($counter >> 8) & 0xFF) . \chr($counter & 0xFF);

        return new self($timestamp . $random . $counterBytes);
    }

    public static function fromHex(string $hex): self
    {
        if (\strlen($hex) !== self::HEX_LENGTH || \preg_match('/^[0-9a-fA-F]{24}$/', $hex) !== 1) {
            throw new MongoException('ObjectId hex string must contain exactly 24 hexadecimal characters');
        }

        $bytes = \hex2bin($hex);

        if ($bytes === false) {
            throw new MongoException('Invalid ObjectId hex string');
        }

        return new self($bytes);
    }

    public function toHex(): string
    {
        return \bin2hex($this->bytes);
    }

    public function __toString(): string
    {
        return $this->toHex();
    }

    public function getTimestamp(): int
    {
        $parts = \unpack('N', \substr($this->bytes, 0, 4));

        if (!\is_array($parts)) {
            throw new MongoException('Failed to read ObjectId timestamp');
        }

        return $parts[1] ?? 0;
    }

    public function equals(self $other): bool
    {
        return \hash_equals($this->bytes, $other->bytes);
    }

    public function toBytes(): string
    {
        return $this->bytes;
    }
}
