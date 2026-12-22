<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;

final class HandshakeCodec
{
    public static function encode(HandshakeMessage $message): string
    {
        return $message->encode();
    }

    /**
     * @return list<HandshakeMessage>
     */
    public static function decodeAll(string $data): array
    {
        $messages = [];
        $offset = 0;
        $length = \strlen($data);

        while ($offset < $length) {
            $before = $offset;
            $messages[] = HandshakeMessage::decode($data, $offset);

            if ($offset <= $before) {
                throw new QuicException('TLS handshake decoder did not advance');
            }
        }

        return $messages;
    }
}
