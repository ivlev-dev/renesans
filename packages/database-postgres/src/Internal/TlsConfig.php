<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Internal;

use Renesans\Database\ConnectionOptions;
use Renesans\Database\Exception\ConnectionException;

final class TlsConfig
{
    public const MODE_DISABLE = 'disable';

    public const MODE_ALLOW = 'allow';

    public const MODE_PREFER = 'prefer';

    public const MODE_REQUIRE = 'require';

    public const MODE_VERIFY_CA = 'verify-ca';

    public const MODE_VERIFY_FULL = 'verify-full';

    /** @var list<string> */
    private const MODES = [
        self::MODE_DISABLE,
        self::MODE_ALLOW,
        self::MODE_PREFER,
        self::MODE_REQUIRE,
        self::MODE_VERIFY_CA,
        self::MODE_VERIFY_FULL,
    ];

    private function __construct(
        public readonly string $mode,
        public readonly ?string $rootCert,
        public readonly ?string $clientCert,
        public readonly ?string $clientKey,
        public readonly ?string $passphrase,
        public readonly string $peerName,
    ) {
    }

    public static function fromOptions(ConnectionOptions $options, string $defaultPeerName): self
    {
        $rawMode = $options->getOption('sslmode', self::MODE_DISABLE);

        if ($rawMode === null) {
            $rawMode = self::MODE_DISABLE;
        }

        if (!\is_string($rawMode)) {
            throw new ConnectionException('Invalid PostgreSQL sslmode option: expected a string');
        }

        $mode = \strtolower(\trim($rawMode));

        if ($mode === '') {
            $mode = self::MODE_DISABLE;
        }

        if (!\in_array($mode, self::MODES, true)) {
            throw new ConnectionException(\sprintf(
                "Unsupported PostgreSQL SSL mode '%s'; supported modes: %s",
                $mode,
                \implode(', ', self::MODES),
            ));
        }

        $peerName = self::parsePeerName($options, $defaultPeerName);

        if ($mode === self::MODE_DISABLE) {
            return new self($mode, null, null, null, null, $peerName);
        }

        $rootCert = self::parseOptionalFile($options, ['sslrootcert', 'ssl_ca'], 'root certificate');
        $clientCert = self::parseOptionalFile($options, ['sslcert', 'ssl_cert'], 'client certificate');
        $clientKey = self::parseOptionalFile($options, ['sslkey', 'ssl_key'], 'client key');
        $passphrase = self::parseOptionalString($options, ['sslpassword', 'ssl_passphrase']);

        if ($clientKey !== null && $clientCert === null) {
            throw new ConnectionException('PostgreSQL sslkey requires sslcert');
        }

        return new self($mode, $rootCert, $clientCert, $clientKey, $passphrase, $peerName);
    }

    public function isEnabled(): bool
    {
        return $this->mode !== self::MODE_DISABLE;
    }

    public function requiresEncryption(): bool
    {
        return $this->mode === self::MODE_REQUIRE
            || $this->mode === self::MODE_VERIFY_CA
            || $this->mode === self::MODE_VERIFY_FULL;
    }

    public function verifiesPeer(): bool
    {
        return $this->mode === self::MODE_VERIFY_CA || $this->mode === self::MODE_VERIFY_FULL;
    }

    public function verifiesPeerName(): bool
    {
        return $this->mode === self::MODE_VERIFY_FULL;
    }

    /**
     * @return array<string, mixed>
     */
    public function contextOptions(): array
    {
        $ssl = [
            'verify_peer' => $this->verifiesPeer(),
            'verify_peer_name' => $this->verifiesPeerName(),
            'allow_self_signed' => false,
            'peer_name' => $this->peerName,
            'SNI_enabled' => true,
        ];

        if ($this->rootCert !== null) {
            $ssl['cafile'] = $this->rootCert;
        }

        if ($this->clientCert !== null) {
            $ssl['local_cert'] = $this->clientCert;
        }

        if ($this->clientKey !== null) {
            $ssl['local_pk'] = $this->clientKey;
        }

        if ($this->passphrase !== null) {
            $ssl['passphrase'] = $this->passphrase;
        }

        return $ssl;
    }

    public function cryptoMethod(): int
    {
        return \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
    }

    private static function parsePeerName(ConnectionOptions $options, string $defaultPeerName): string
    {
        $value = $options->getOption('ssl_peer_name');

        if ($value === null) {
            $value = $defaultPeerName;
        }

        if (!\is_string($value) || \trim($value) === '') {
            throw new ConnectionException('PostgreSQL ssl_peer_name must be a non-empty string');
        }

        return \trim($value);
    }

    /**
     * @param list<string> $keys
     */
    private static function parseOptionalFile(ConnectionOptions $options, array $keys, string $label): ?string
    {
        $value = self::firstOption($options, $keys);

        if ($value === null) {
            return null;
        }

        if (!\is_string($value) || \trim($value) === '') {
            throw new ConnectionException(\sprintf('PostgreSQL %s path must be a non-empty string', $label));
        }

        $path = \trim($value);

        if (!\is_file($path) || !\is_readable($path)) {
            throw new ConnectionException(\sprintf('PostgreSQL %s file is not readable: %s', $label, $path));
        }

        return $path;
    }

    /**
     * @param list<string> $keys
     */
    private static function parseOptionalString(ConnectionOptions $options, array $keys): ?string
    {
        $value = self::firstOption($options, $keys);

        if ($value === null) {
            return null;
        }

        if (!\is_string($value)) {
            throw new ConnectionException('PostgreSQL sslpassword must be a string');
        }

        return $value === '' ? null : $value;
    }

    /**
     * @param list<string> $keys
     */
    private static function firstOption(ConnectionOptions $options, array $keys): mixed
    {
        foreach ($keys as $key) {
            $value = $options->getOption($key);

            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }
}
