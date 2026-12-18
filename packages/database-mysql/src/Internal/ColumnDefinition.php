<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Internal;

final class ColumnDefinition
{
    public function __construct(
        public readonly string $name,
        public readonly int $type,
        public readonly int $flags,
        public readonly int $charset,
    ) {
    }

    public static function parse(string $payload): self
    {
        $offset = 0;

        PacketCodec::readLenencString($payload, $offset);
        PacketCodec::readLenencString($payload, $offset);
        PacketCodec::readLenencString($payload, $offset);
        PacketCodec::readLenencString($payload, $offset);
        $name = PacketCodec::readLenencString($payload, $offset);
        PacketCodec::readLenencString($payload, $offset);

        if ($offset < strlen($payload)) {
            $offset++;
        }

        $charset = PacketCodec::readUnsignedShort($payload, $offset);
        $offset += 4;
        $type = ord($payload[$offset] ?? "\x00");
        $offset++;
        $flags = PacketCodec::readUnsignedShort($payload, $offset);

        return new self($name ?? '', $type, $flags, $charset);
    }

    public function isUnsigned(): bool
    {
        return ($this->flags & Protocol::UNSIGNED_FLAG) !== 0;
    }
}
