<?php

declare(strict_types=1);

namespace Renesans\WebSocket;

final class Message
{
    public function __construct(
        public readonly Opcode $opcode,
        public readonly string $payload,
    ) {
        if ($opcode !== Opcode::Text && $opcode !== Opcode::Binary) {
            throw new \InvalidArgumentException('Message opcode must be Text or Binary');
        }
    }

    public static function text(string $text): self
    {
        return new self(Opcode::Text, $text);
    }

    public static function binary(string $data): self
    {
        return new self(Opcode::Binary, $data);
    }

    public function isText(): bool
    {
        return $this->opcode === Opcode::Text;
    }

    public function isBinary(): bool
    {
        return $this->opcode === Opcode::Binary;
    }
}
