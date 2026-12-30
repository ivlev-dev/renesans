<?php

declare(strict_types=1);

namespace Renesans\WebSocket;

use Renesans\WebSocket\Internal\Handshake;

final class WebSocketOptions
{
    /**
     * @var list<string>|null
     */
    public readonly ?array $allowedOrigins;

    /**
     * @param list<string> $subprotocols
     * @param list<string>|null $allowedOrigins
     */
    public function __construct(
        public readonly int $maxFrameBytes = 1_048_576,
        public readonly int $maxMessageBytes = 16_777_216,
        public readonly array $subprotocols = [],
        public readonly bool $autoPong = true,
        ?array $allowedOrigins = null,
        public readonly bool $tlsVerifyPeer = true,
        public readonly bool $tlsVerifyPeerName = true,
        public readonly ?string $tlsCaFile = null,
        public readonly ?string $tlsPeerName = null,
        public readonly bool $tlsAllowSelfSigned = false,
        public readonly ?float $writeTimeout = 1.0,
    ) {
        if ($maxFrameBytes < 1) {
            throw new \InvalidArgumentException('Max frame bytes must be at least 1');
        }

        if ($maxMessageBytes < 1) {
            throw new \InvalidArgumentException('Max message bytes must be at least 1');
        }

        if ($writeTimeout !== null && (!\is_finite($writeTimeout) || $writeTimeout < 0.0)) {
            throw new \InvalidArgumentException('Write timeout must be a finite non-negative number or null');
        }

        $seen = [];

        foreach ($subprotocols as $protocol) {
            if (!self::isString($protocol)) {
                throw new \InvalidArgumentException('Subprotocol must be a non-empty string');
            }

            if ($protocol === '') {
                throw new \InvalidArgumentException('Subprotocol must be a non-empty string');
            }

            if (\preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $protocol) !== 1) {
                throw new \InvalidArgumentException('Invalid subprotocol token: ' . $protocol);
            }

            if (isset($seen[$protocol])) {
                throw new \InvalidArgumentException('Duplicate subprotocol: ' . $protocol);
            }

            $seen[$protocol] = true;
        }

        if ($allowedOrigins !== null) {
            $normalized = [];

            foreach ($allowedOrigins as $origin) {
                if (!self::isString($origin)) {
                    throw new \InvalidArgumentException('Allowed origin must be a string');
                }

                $canonical = Handshake::normalizeOrigin($origin);

                if ($canonical === null) {
                    throw new \InvalidArgumentException('Invalid allowed origin: ' . $origin);
                }

                if (!\in_array($canonical, $normalized, true)) {
                    $normalized[] = $canonical;
                }
            }

            $this->allowedOrigins = $normalized;
        } else {
            $this->allowedOrigins = null;
        }

        if ($tlsCaFile !== null && ($tlsCaFile === '' || \str_contains($tlsCaFile, "\0"))) {
            throw new \InvalidArgumentException('TLS CA file must be a non-empty path');
        }

        if ($tlsPeerName !== null && ($tlsPeerName === '' || \str_contains($tlsPeerName, "\0"))) {
            throw new \InvalidArgumentException('TLS peer name must not be empty');
        }
    }

    private static function isString(mixed $value): bool
    {
        return \is_string($value);
    }
}
