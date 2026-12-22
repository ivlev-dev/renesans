<?php

declare(strict_types=1);

namespace Renesans\Quic\Crypto;

use Renesans\Quic\ConnectionId;

/**
 * QUIC v1 Initial secrets and keys (RFC 9001 Section 5.2).
 */
final readonly class InitialSecrets
{
    private const string INITIAL_SALT_HEX = '38762cf7f55934b34d179ae6a4c80cadccbb7f0a';

    private function __construct(
        public string $clientSecret,
        public string $serverSecret,
    ) {
    }

    public static function derive(ConnectionId $destinationConnectionId): self
    {
        $salt = \hex2bin(self::INITIAL_SALT_HEX);

        if ($salt === false) {
            throw new \LogicException('Invalid Initial salt constant');
        }

        $initialSecret = Hkdf::extract($salt, $destinationConnectionId->bytes);
        $clientSecret = Hkdf::expandLabel($initialSecret, 'client in', '', 32);
        $serverSecret = Hkdf::expandLabel($initialSecret, 'server in', '', 32);

        return new self($clientSecret, $serverSecret);
    }

    public function clientKeys(): PacketKeys
    {
        return self::keysFromSecret($this->clientSecret);
    }

    public function serverKeys(): PacketKeys
    {
        return self::keysFromSecret($this->serverSecret);
    }

    public static function keysFromSecret(string $secret): PacketKeys
    {
        return new PacketKeys(
            Hkdf::expandLabel($secret, 'quic key', '', 16),
            Hkdf::expandLabel($secret, 'quic iv', '', 12),
            Hkdf::expandLabel($secret, 'quic hp', '', 16),
        );
    }
}
