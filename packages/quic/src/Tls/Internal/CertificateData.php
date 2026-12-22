<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use Renesans\Quic\QuicException;

final class CertificateData
{
    private const int CACHE_LIMIT = 64;

    /** @var array<string, self> */
    private static array $cache = [];

    public const string EXT_SUBJECT_ALT_NAME = '551d11';
    public const string EXT_BASIC_CONSTRAINTS = '551d13';
    public const string EXT_KEY_USAGE = '551d0f';
    public const string EXT_EXTENDED_KEY_USAGE = '551d25';
    public const string EXT_NAME_CONSTRAINTS = '551d1e';
    public const string EXT_CERTIFICATE_POLICIES = '551d20';
    public const string EXT_POLICY_MAPPINGS = '551d21';
    public const string EXT_POLICY_CONSTRAINTS = '551d24';
    public const string EXT_INHIBIT_ANY_POLICY = '551d36';
    public const string EXT_CRL_DISTRIBUTION_POINTS = '551d1f';
    public const string EXT_FRESHEST_CRL = '551d2e';
    public const string EXT_AUTHORITY_INFO_ACCESS = '2b06010505070101';
    public const string OID_OCSP_SIGNING = '2b06010505070309';
    public const string OID_OCSP_ACCESS_METHOD = '2b06010505073001';
    public const string OID_CA_ISSUERS_ACCESS_METHOD = '2b06010505073002';
    public const string EXT_SUBJECT_KEY_IDENTIFIER = '551d0e';
    public const string EXT_AUTHORITY_KEY_IDENTIFIER = '551d23';

    private ?OpenSSLAsymmetricKey $publicKeyCache = null;

    /**
     * @param array<string, mixed> $parsed
     * @param array<string, string> $extensions
     */
    public function __construct(
        public readonly OpenSSLCertificate $cert,
        public readonly array $parsed,
        public readonly string $pem,
        public readonly string $id,
        public readonly string $der,
        public readonly array $extensions,
        public readonly string $subjectDer,
        public readonly string $issuerDer,
        public readonly string $publicKeyBits,
        public readonly string $spkiDer,
        /** @var list<string> */
        public readonly array $criticalOids = [],
    ) {
    }

    public static function fromPem(string $pem): self
    {
        $der = self::derFromPem($pem);

        if (isset(self::$cache[$der])) {
            return self::$cache[$der];
        }

        return self::parsePem($pem, $der);
    }

    public static function fromDer(string $der): self
    {
        if ($der === '') {
            throw new QuicException('Empty DER certificate');
        }

        if (isset(self::$cache[$der])) {
            return self::$cache[$der];
        }

        return self::parsePem(
            "-----BEGIN CERTIFICATE-----\n"
            . \chunk_split(\base64_encode($der), 64, "\n")
            . "-----END CERTIFICATE-----\n",
            $der,
        );
    }

    private static function parsePem(string $pem, string $der): self
    {
        // Invalid key/certificate material is expected input; failure is reported via false.
        $cert = @\openssl_x509_read($pem);

        if ($cert === false) {
            throw new QuicException('Invalid X.509 certificate');
        }

        $parsed = \openssl_x509_parse($cert);

        if ($parsed === false) {
            throw new QuicException('Unable to parse X.509 certificate');
        }

        $exportedPem = '';
        \openssl_x509_export($cert, $exportedPem);

        $certificate = self::build($cert, $parsed, $exportedPem, $der);
        self::remember($der, $certificate);

        return $certificate;
    }

    private static function remember(string $der, self $certificate): void
    {
        $oldestKey = \array_key_first(self::$cache);

        if ($oldestKey !== null && \count(self::$cache) >= self::CACHE_LIMIT) {
            unset(self::$cache[$oldestKey]);
        }

        self::$cache[$der] = $certificate;
    }

    /**
     * @param array<string, mixed> $parsed
     */
    private static function build(OpenSSLCertificate $cert, array $parsed, string $pem, string $der): self
    {
        $offset = 0;
        $root = Der::read($der, $offset);

        if ($root['tag'] !== 0x30 || $offset !== \strlen($der)) {
            throw new QuicException('Invalid X.509 certificate DER');
        }

        $certificateParts = Der::children($root['value']);

        if (\count($certificateParts) !== 3 || $certificateParts[0]['tag'] !== 0x30) {
            throw new QuicException('Invalid X.509 certificate structure');
        }

        $tbsParts = Der::children($certificateParts[0]['value']);
        $index = 0;

        // optional version
        if (isset($tbsParts[$index]) && $tbsParts[$index]['tag'] === 0xA0) {
            $index++;
        }

        // serialNumber
        if (!isset($tbsParts[$index]) || $tbsParts[$index]['tag'] !== 0x02) {
            throw new QuicException('Invalid X.509 certificate serial number');
        }
        $index++;

        // signature algorithm
        if (!isset($tbsParts[$index]) || $tbsParts[$index]['tag'] !== 0x30) {
            throw new QuicException('Invalid X.509 certificate signature algorithm');
        }
        $index++;

        // issuer name
        if (!isset($tbsParts[$index]) || $tbsParts[$index]['tag'] !== 0x30) {
            throw new QuicException('Invalid X.509 certificate issuer');
        }
        $issuerDer = $tbsParts[$index]['raw'];
        $index++;

        // validity
        if (!isset($tbsParts[$index]) || $tbsParts[$index]['tag'] !== 0x30) {
            throw new QuicException('Invalid X.509 certificate validity');
        }
        $index++;

        // subject name
        if (!isset($tbsParts[$index]) || $tbsParts[$index]['tag'] !== 0x30) {
            throw new QuicException('Invalid X.509 certificate subject');
        }
        $subjectDer = $tbsParts[$index]['raw'];
        $index++;

        // subjectPublicKeyInfo
        if (!isset($tbsParts[$index]) || $tbsParts[$index]['tag'] !== 0x30) {
            throw new QuicException('Invalid X.509 certificate public key');
        }
        $spkiDer = $tbsParts[$index]['raw'];
        $spkiParts = Der::children($tbsParts[$index]['value']);

        if (\count($spkiParts) !== 2 || $spkiParts[0]['tag'] !== 0x30 || $spkiParts[1]['tag'] !== 0x03) {
            throw new QuicException('Invalid X.509 certificate public key');
        }

        $publicKey = $spkiParts[1]['value'];

        if ($publicKey === '' || \ord($publicKey[0]) !== 0) {
            throw new QuicException('Invalid X.509 certificate public key');
        }

        $publicKeyBits = \substr($publicKey, 1);
        $index++;

        // optional issuerUniqueID / subjectUniqueID
        while (isset($tbsParts[$index]) && \in_array($tbsParts[$index]['tag'], [0x81, 0x82, 0xA1, 0xA2], true)) {
            $index++;
        }

        $extensions = [];
        $criticalOids = [];

        if (isset($tbsParts[$index]) && $tbsParts[$index]['tag'] === 0xA3) {
            $extensionSequence = Der::children($tbsParts[$index]['value']);

            if (\count($extensionSequence) !== 1 || $extensionSequence[0]['tag'] !== 0x30) {
                throw new QuicException('Invalid X.509 certificate extensions');
            }

            foreach (Der::children($extensionSequence[0]['value']) as $extension) {
                if ($extension['tag'] !== 0x30) {
                    continue;
                }

                $extensionParts = Der::children($extension['value']);

                if (\count($extensionParts) < 2 || $extensionParts[0]['tag'] !== 0x06) {
                    continue;
                }

                $oidHex = Der::oidHex($extensionParts[0]['value']);
                $value = null;
                $critical = false;

                foreach (\array_slice($extensionParts, 1) as $part) {
                    if ($part['tag'] === 0x01) {
                        $critical = $part['value'] !== "\x00";

                        continue;
                    }

                    if ($part['tag'] === 0x04 && $value === null) {
                        $value = $part['value'];
                    }
                }

                if ($critical) {
                    $criticalOids[] = $oidHex;
                }

                if ($value !== null) {
                    $extensions[$oidHex] = $value;
                }
            }
        }

        return new self(
            $cert,
            $parsed,
            $pem,
            \hash('sha256', $pem),
            $der,
            $extensions,
            $subjectDer,
            $issuerDer,
            $publicKeyBits,
            $spkiDer,
            $criticalOids,
        );
    }

    public function extension(string $oidHex): ?string
    {
        return $this->extensions[$oidHex] ?? null;
    }

    public function publicKey(): OpenSSLAsymmetricKey
    {
        if ($this->publicKeyCache !== null) {
            return $this->publicKeyCache;
        }

        // Invalid key/certificate material is expected input; failure is reported via false.
        $key = @\openssl_pkey_get_public($this->pem);

        if ($key === false) {
            throw new QuicException('Unable to extract public key from certificate');
        }

        return $this->publicKeyCache = $key;
    }

    /**
     * @return list<string>
     */
    public function crlDistributionPointUris(): array
    {
        return self::distributionPointUris($this->extension(self::EXT_CRL_DISTRIBUTION_POINTS));
    }

    /**
     * @return list<string>
     */
    public function freshestCrlUris(): array
    {
        return self::distributionPointUris($this->extension(self::EXT_FRESHEST_CRL));
    }

    /**
     * @return list<string>
     */
    public function ocspUris(): array
    {
        return $this->authorityInfoAccessUris(self::OID_OCSP_ACCESS_METHOD);
    }

    /**
     * @return list<string>
     */
    public function caIssuersUris(): array
    {
        return $this->authorityInfoAccessUris(self::OID_CA_ISSUERS_ACCESS_METHOD);
    }

    /**
     * @return list<string>
     */
    private function authorityInfoAccessUris(string $accessMethodOidHex): array
    {
        $value = $this->extension(self::EXT_AUTHORITY_INFO_ACCESS);

        if ($value === null) {
            return [];
        }

        $root = self::readDer($value);

        if ($root['tag'] !== 0x30) {
            throw new QuicException('Invalid AuthorityInfoAccess extension');
        }

        $uris = [];

        foreach (Der::children($root['value']) as $description) {
            if ($description['tag'] !== 0x30) {
                continue;
            }

            $parts = Der::children($description['value']);

            if (\count($parts) < 2 || $parts[0]['tag'] !== 0x06 || $parts[1]['tag'] !== 0x86) {
                continue;
            }

            if (Der::oidHex($parts[0]['value']) !== $accessMethodOidHex) {
                continue;
            }

            $uri = \trim($parts[1]['value']);

            if ($uri !== '') {
                $uris[] = $uri;
            }
        }

        return $uris;
    }

    /**
     * @return list<string>
     */
    public function dnsNamesFromSans(): array
    {
        $names = [];

        foreach ($this->subjectAltGeneralNames() as $generalName) {
            if ($generalName['tag'] === 0x82) {
                $name = \strtolower(\rtrim(\trim($generalName['value']), '.'));

                if ($name !== '') {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * @return list<array{tag: int, value: string}>
     */
    public function subjectAltGeneralNames(): array
    {
        $value = $this->extension(self::EXT_SUBJECT_ALT_NAME);

        if ($value === null) {
            return [];
        }

        $root = self::readDer($value);

        if ($root['tag'] !== 0x30) {
            throw new QuicException('Invalid subjectAltName extension');
        }

        $names = [];

        foreach (Der::children($root['value']) as $generalName) {
            $names[] = ['tag' => $generalName['tag'], 'value' => $generalName['value']];
        }

        return $names;
    }

    public function hasExtendedKeyUsage(string $oidHex): bool
    {
        $value = $this->extension(self::EXT_EXTENDED_KEY_USAGE);

        if ($value === null) {
            return false;
        }

        try {
            $root = self::readDer($value);
        } catch (QuicException) {
            return false;
        }

        if ($root['tag'] !== 0x30) {
            return false;
        }

        foreach (Der::children($root['value']) as $part) {
            if ($part['tag'] === 0x06 && Der::oidHex($part['value']) === $oidHex) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function distributionPointUris(?string $value): array
    {
        if ($value === null) {
            return [];
        }

        $root = self::readDer($value);

        if ($root['tag'] !== 0x30) {
            throw new QuicException('Invalid CRL distribution points extension');
        }

        $uris = [];
        self::collectUris($root['value'], $uris);

        return \array_values(\array_unique($uris));
    }

    /**
     * @param list<string> $uris
     */
    private static function collectUris(string $value, array &$uris): void
    {
        foreach (Der::children($value) as $node) {
            if ($node['tag'] === 0x86) {
                $uri = \trim($node['value']);

                if ($uri !== '') {
                    $uris[] = $uri;
                }

                continue;
            }

            if (($node['tag'] & 0x20) !== 0) {
                self::collectUris($node['value'], $uris);
            }
        }
    }

    /**
     * @return array{tag: int, value: string, raw: string, next: int}
     */
    private static function readDer(string $value): array
    {
        $offset = 0;
        $root = Der::read($value, $offset);

        if ($offset !== \strlen($value)) {
            throw new QuicException('Trailing data in X.509 extension');
        }

        return $root;
    }

    private static function derFromPem(string $pem): string
    {
        if (\preg_match('/-----BEGIN CERTIFICATE-----\s*(.+?)\s*-----END CERTIFICATE-----/s', $pem, $matches) !== 1) {
            throw new QuicException('Invalid PEM certificate');
        }

        $base64 = \preg_replace('/\s+/', '', $matches[1]);

        if (!\is_string($base64)) {
            throw new QuicException('Invalid PEM certificate');
        }

        $der = \base64_decode($base64, true);

        if ($der === false || $der === '') {
            throw new QuicException('Invalid PEM certificate');
        }

        return $der;
    }
}
