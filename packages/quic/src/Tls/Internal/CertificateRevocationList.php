<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

use Renesans\Quic\QuicException;

final readonly class CertificateRevocationList
{
    /**
     * @param list<string> $revokedSerials
     */
    public function __construct(
        public string $tbsRaw,
        public string $signatureAlgorithmOidHex,
        public string $signature,
        public array $revokedSerials,
    ) {
    }

    public static function fromPem(string $pem): self
    {
        if (\preg_match('/-----BEGIN (?:X509 )?CRL-----\s*(.+?)\s*-----END (?:X509 )?CRL-----/s', $pem, $matches) !== 1) {
            throw new QuicException('Invalid CRL PEM');
        }

        $base64 = \preg_replace('/\s+/', '', $matches[1]);

        if (!\is_string($base64)) {
            throw new QuicException('Invalid CRL PEM');
        }

        $der = \base64_decode($base64, true);

        if ($der === false) {
            throw new QuicException('Invalid CRL PEM');
        }

        return self::fromDer($der);
    }

    public static function fromDer(string $der): self
    {
        $offset = 0;
        $root = Der::read($der, $offset);

        if ($root['tag'] !== 0x30 || $offset !== \strlen($der)) {
            throw new QuicException('Invalid CRL structure');
        }

        $parts = Der::children($root['value']);

        if (\count($parts) !== 3 || $parts[0]['tag'] !== 0x30 || $parts[1]['tag'] !== 0x30 || $parts[2]['tag'] !== 0x03) {
            throw new QuicException('Invalid CRL structure');
        }

        $algorithmParts = Der::children($parts[1]['value']);

        if ($algorithmParts === [] || $algorithmParts[0]['tag'] !== 0x06) {
            throw new QuicException('Invalid CRL signature algorithm');
        }

        $signatureValue = $parts[2]['value'];

        if ($signatureValue === '' || \ord($signatureValue[0]) !== 0) {
            throw new QuicException('Invalid CRL signature');
        }

        $signature = \substr($signatureValue, 1);
        $tbs = $parts[0];
        $tbsParts = Der::children($tbs['value']);
        $index = 0;

        if (isset($tbsParts[$index]) && $tbsParts[$index]['tag'] === 0x02) {
            $index++;
        }

        // signature AlgorithmIdentifier
        if (!isset($tbsParts[$index]) || $tbsParts[$index]['tag'] !== 0x30) {
            throw new QuicException('Invalid CRL TBS signature algorithm');
        }
        $index++;

        // issuer Name
        if (!isset($tbsParts[$index]) || $tbsParts[$index]['tag'] !== 0x30) {
            throw new QuicException('Invalid CRL issuer');
        }
        $index++;

        // thisUpdate
        if (!isset($tbsParts[$index]) || !\in_array($tbsParts[$index]['tag'], [0x17, 0x18], true)) {
            throw new QuicException('Invalid CRL thisUpdate');
        }
        $index++;

        // optional nextUpdate
        if (isset($tbsParts[$index]) && \in_array($tbsParts[$index]['tag'], [0x17, 0x18], true)) {
            $index++;
        }

        $revoked = [];

        if (isset($tbsParts[$index]) && $tbsParts[$index]['tag'] === 0x30) {
            foreach (Der::children($tbsParts[$index]['value']) as $entry) {
                if ($entry['tag'] !== 0x30) {
                    continue;
                }

                $entryParts = Der::children($entry['value']);

                if (isset($entryParts[0]) && $entryParts[0]['tag'] === 0x02) {
                    $revoked[] = Der::normalizeSerialHex($entryParts[0]['value']);
                }
            }
        }

        return new self(
            $tbs['raw'],
            Der::oidHex($algorithmParts[0]['value']),
            $signature,
            $revoked,
        );
    }

    public function revokes(string $serialHex): bool
    {
        return \in_array($serialHex, $this->revokedSerials, true);
    }
}
