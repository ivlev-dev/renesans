<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

final readonly class HandshakeOutput
{
    /**
     * @param list<HandshakeMessage> $messages
     */
    public function __construct(
        public EncryptionLevel $level,
        public array $messages,
    ) {
    }

    public function encode(): string
    {
        $bytes = '';

        foreach ($this->messages as $message) {
            $bytes .= $message->encode();
        }

        return $bytes;
    }
}
