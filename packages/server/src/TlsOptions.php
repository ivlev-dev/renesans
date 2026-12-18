<?php

declare(strict_types=1);

namespace Renesans\Server;

final class TlsOptions
{
    public readonly string $localCert;

    public readonly ?string $localKey;

    public readonly ?string $passphrase;

    /** @var list<string> */
    public readonly array $alpnProtocols;

    public readonly bool $verifyPeer;

    public readonly ?string $ciphers;

    public readonly float $handshakeTimeout;

    /**
     * @param list<string> $alpnProtocols
     */
    public function __construct(
        string $localCert,
        ?string $localKey = null,
        ?string $passphrase = null,
        array $alpnProtocols = [],
        bool $verifyPeer = false,
        ?string $ciphers = null,
        float $handshakeTimeout = 5.0,
    ) {
        $this->localCert = self::requireNonEmptyString($localCert, 'Local certificate');
        $this->localKey = $localKey === null ? null : self::requireNonEmptyString($localKey, 'Local key');
        $this->passphrase = $passphrase === null ? null : self::requireNonEmptyString($passphrase, 'Passphrase');
        $this->ciphers = $ciphers === null ? null : self::requireNonEmptyString($ciphers, 'Ciphers');
        $this->alpnProtocols = self::validateAlpnProtocols($alpnProtocols);
        $this->verifyPeer = $verifyPeer;
        $this->handshakeTimeout = $handshakeTimeout;

        if (!\is_finite($this->handshakeTimeout) || $this->handshakeTimeout < 0.0) {
            throw new \InvalidArgumentException('Handshake timeout must be a finite non-negative number');
        }
    }

    private static function requireNonEmptyString(string $value, string $name): string
    {
        $trimmed = \trim($value);

        if ($trimmed === '') {
            throw new \InvalidArgumentException($name . ' must not be empty');
        }

        return $trimmed;
    }

    /**
     * @param list<string> $protocols
     * @return list<string>
     */
    private static function validateAlpnProtocols(array $protocols): array
    {
        $result = [];
        $seen = [];

        foreach ($protocols as $protocol) {
            if ($protocol === '') {
                throw new \InvalidArgumentException('ALPN protocol must not be empty');
            }

            if (\str_contains($protocol, ',')) {
                throw new \InvalidArgumentException('ALPN protocol must not contain commas');
            }

            if (\preg_match('/^[\x21-\x2B\x2D-\x7E]+$/D', $protocol) !== 1) {
                throw new \InvalidArgumentException('ALPN protocol contains invalid characters');
            }

            if (isset($seen[$protocol])) {
                throw new \InvalidArgumentException('Duplicate ALPN protocol: ' . $protocol);
            }

            $seen[$protocol] = true;
            $result[] = $protocol;
        }

        return $result;
    }
}
