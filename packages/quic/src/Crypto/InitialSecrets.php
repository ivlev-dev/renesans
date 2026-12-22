<?php

declare(strict_types=1);

namespace Renesans\Quic\Crypto;

use Renesans\Quic\ConnectionId;

/**
 * QUIC v1 Initial secrets and keys (RFC 9001 Section 5.2).
 */
final readonly class InitialSecrets
{
    private const string INITIAL_SALT = "\x38\x76\x2c\xf7\xf5\x59\x34\xb3\x4d\x17\x9a\xe6\xa4\xc8\x0c\xad\xcc\xbb\x7f\x0a";

    private function __construct(
        public string $clientSecret,
        public string $serverSecret,
    ) {
    }

    public static function derive(ConnectionId $destinationConnectionId): self
    {
        $initialSecret = Hkdf::extract(self::INITIAL_SALT, $destinationConnectionId->bytes);
        $clientSecret = Hkdf::expandLabelEmpty($initialSecret, 'client in', 32);
        $serverSecret = Hkdf::expandLabelEmpty($initialSecret, 'server in', 32);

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
            Hkdf::expandLabelEmpty($secret, 'quic key', 16),
            Hkdf::expandLabelEmpty($secret, 'quic iv', 12),
            Hkdf::expandLabelEmpty($secret, 'quic hp', 16),
        );
    }
}
