<?php

declare(strict_types=1);

namespace Renesans\Redis\Internal;

use Renesans\Redis\Exception\ConnectionException;
use Renesans\Redis\RedisOptions;

/**
 * @internal
 */
final class TlsConfig
{
    private function __construct(
        private readonly bool $enabled,
        private readonly ?string $caFile,
        private readonly ?string $certFile,
        private readonly ?string $keyFile,
        private readonly ?string $passphrase,
        private readonly ?string $peerName,
        private readonly bool $verifyPeer,
        private readonly bool $verifyPeerName,
        private readonly string $minVersion,
    ) {
    }

    public static function fromOptions(RedisOptions $options): self
    {
        if (!$options->tls) {
            return new self(false, null, null, null, null, null, false, false, '1.2');
        }

        $caFile = self::requireReadableFile($options->tlsCaFile, 'CA');
        $certFile = self::requireReadableFile($options->tlsCert, 'certificate');
        $keyFile = self::requireReadableFile($options->tlsKey, 'private key');
        $passphrase = $options->tlsPassphrase === null || $options->tlsPassphrase === ''
            ? null
            : $options->tlsPassphrase;

        if ($keyFile !== null && $certFile === null) {
            throw new ConnectionException('Redis TLS private key requires a client certificate');
        }

        if ($passphrase !== null && $certFile === null) {
            throw new ConnectionException('Redis TLS passphrase requires a client certificate');
        }

        $peerName = $options->tlsPeerName ?? self::defaultPeerName($options->host);

        if ($peerName === null) {
            if ($options->tlsVerifyPeerName) {
                throw new ConnectionException('Redis TLS peer name is required for Unix socket connections');
            }

            if ($options->tlsVerifyPeer) {
                $peerName = $options->host;
            }
        }

        return new self(
            true,
            $caFile,
            $certFile,
            $keyFile,
            $passphrase,
            $peerName,
            $options->tlsVerifyPeer,
            $options->tlsVerifyPeerName,
            $options->tlsMinVersion,
        );
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * @return array<string, mixed>
     */
    public function contextOptions(): array
    {
        if (!$this->enabled) {
            return [];
        }

        $ssl = [
            'verify_peer' => $this->verifyPeer,
            'verify_peer_name' => $this->verifyPeer && $this->verifyPeerName,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
            'capture_peer_cert' => true,
        ];

        if ($this->peerName !== null) {
            $ssl['peer_name'] = $this->peerName;
        }

        if ($this->caFile !== null) {
            $ssl['cafile'] = $this->caFile;
        }

        if ($this->certFile !== null) {
            $ssl['local_cert'] = $this->certFile;
        }

        if ($this->keyFile !== null) {
            $ssl['local_pk'] = $this->keyFile;
        }

        if ($this->passphrase !== null) {
            $ssl['passphrase'] = $this->passphrase;
        }

        return $ssl;
    }

    public function cryptoMethod(): int
    {
        if ($this->minVersion === '1.3') {
            return \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        }

        return \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
    }

    private static function requireReadableFile(?string $path, string $label): ?string
    {
        if ($path === null) {
            return null;
        }

        if (!\is_file($path) || !\is_readable($path)) {
            throw new ConnectionException(\sprintf('Redis TLS %s file is not readable: %s', $label, $path));
        }

        return $path;
    }

    private static function defaultPeerName(string $host): ?string
    {
        if (\str_starts_with($host, 'unix://')) {
            return null;
        }

        if (\str_starts_with($host, '/')) {
            return null;
        }

        $trimmed = \trim($host, '[]');

        return $trimmed === '' ? null : $trimmed;
    }
}
