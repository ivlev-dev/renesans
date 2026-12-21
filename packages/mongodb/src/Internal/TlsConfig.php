<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Internal;

use Renesans\MongoDb\Exception\ConnectionException;
use Renesans\MongoDb\MongoClientOptions;

/**
 * @internal
 */
final class TlsConfig
{
    private function __construct(
        private readonly bool $enabled,
        private readonly ?string $caFile,
        private readonly ?string $certificateKeyFile,
        private readonly ?string $certificateKeyPassword,
        private readonly ?string $peerName,
        private readonly bool $verifyPeer,
        private readonly bool $verifyPeerName,
    ) {
    }

    public static function fromOptions(MongoClientOptions $options): self
    {
        if (!$options->tls) {
            return new self(false, null, null, null, null, false, false);
        }

        $caFile = self::requireReadableFile($options->tlsCaFile, 'tlsCAFile');
        $certificateKeyFile = self::requireReadableFile(
            $options->tlsCertificateKeyFile,
            'tlsCertificateKeyFile',
        );
        $certificateKeyPassword = $options->tlsCertificateKeyFilePassword === null
            || $options->tlsCertificateKeyFilePassword === ''
            ? null
            : $options->tlsCertificateKeyFilePassword;

        if ($certificateKeyPassword !== null && $certificateKeyFile === null) {
            throw new ConnectionException(
                'MongoDB tlsCertificateKeyFilePassword requires tlsCertificateKeyFile',
            );
        }

        $insecure = $options->tlsInsecure;
        $verifyPeer = !$insecure && !$options->tlsAllowInvalidCertificates;
        $verifyPeerName = !$insecure;
        $peerName = \trim($options->host, '[]');

        if ($peerName === '') {
            throw new ConnectionException('MongoDB TLS peer name must not be empty');
        }

        return new self(
            true,
            $caFile,
            $certificateKeyFile,
            $certificateKeyPassword,
            $peerName,
            $verifyPeer,
            $verifyPeerName,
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
            'verify_peer_name' => $this->verifyPeerName,
            'allow_self_signed' => false,
            'peer_name' => $this->peerName,
            'SNI_enabled' => true,
            'capture_peer_cert' => true,
        ];

        if ($this->caFile !== null) {
            $ssl['cafile'] = $this->caFile;
        }

        if ($this->certificateKeyFile !== null) {
            $ssl['local_cert'] = $this->certificateKeyFile;
        }

        if ($this->certificateKeyPassword !== null) {
            $ssl['passphrase'] = $this->certificateKeyPassword;
        }

        return $ssl;
    }

    public function cryptoMethod(): int
    {
        return \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
    }

    private static function requireReadableFile(?string $path, string $name): ?string
    {
        if ($path === null) {
            return null;
        }

        if (!\is_file($path) || !\is_readable($path)) {
            throw new ConnectionException(\sprintf('MongoDB %s is not readable: %s', $name, $path));
        }

        return $path;
    }
}
