<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use OpenSSLCertificate;
use OpenSSLAsymmetricKey;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\Internal\CertificateRevocationList;
use Renesans\Quic\Tls\Internal\OcspResponse;

/**
 * X.509 trust store and chain/hostname validator for TLS 1.3 client handshakes.
 * Pure OpenSSL extension; no external CA bundle is required unless configured.
 */
final class CertificateValidator
{
    /** @var list<array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string}> */
    private array $trusted = [];

    /** @var list<CertificateRevocationList> */
    private array $crls = [];

    /** @var list<string> */
    private array $allowedPolicies = [];

    /**
     * @param list<string> $trustedCertificatesPem
     * @param list<string> $crlsPem
     * @param list<string> $allowedPolicies
     */
    public function __construct(array $trustedCertificatesPem, array $crlsPem = [], array $allowedPolicies = [])
    {
        if ($trustedCertificatesPem === []) {
            throw new InvalidArgumentException('CertificateValidator requires at least one trusted certificate');
        }

        foreach ($trustedCertificatesPem as $pem) {
            foreach (self::splitPem($pem) as $certificatePem) {
                $this->trusted[] = self::parseCertificate($certificatePem);
            }
        }

        if ($this->trusted === []) {
            throw new InvalidArgumentException('CertificateValidator found no PEM certificates');
        }

        foreach ($crlsPem as $crlPem) {
            foreach (self::splitCrlPem($crlPem) as $crl) {
                $this->crls[] = CertificateRevocationList::fromPem($crl);
            }
        }

        foreach ($allowedPolicies as $policy) {
            if ($policy === '') {
                throw new InvalidArgumentException('Allowed policy OID must not be empty');
            }

            $this->allowedPolicies[] = $policy;
        }
    }

    /**
     * @param list<string> $crlsPem
     * @param list<string> $allowedPolicies
     */
    public static function fromPem(string $pem, array $crlsPem = [], array $allowedPolicies = []): self
    {
        return new self([$pem], $crlsPem, $allowedPolicies);
    }

    public static function fromFile(string $path): self
    {
        if (!\is_file($path) || !\is_readable($path)) {
            throw new InvalidArgumentException('Trust certificate file is not readable: ' . $path);
        }

        $contents = \file_get_contents($path);

        if ($contents === false) {
            throw new InvalidArgumentException('Failed to read trust certificate file: ' . $path);
        }

        return new self([$contents]);
    }

    public static function fromSystemStore(): self
    {
        $locations = \openssl_get_cert_locations();
        $defaultFile = $locations['default_cert_file'] ?? null;

        if (\is_string($defaultFile) && \is_file($defaultFile) && \is_readable($defaultFile)) {
            return self::fromFile($defaultFile);
        }

        $defaultDir = $locations['default_cert_dir'] ?? null;

        if (\is_string($defaultDir) && \is_dir($defaultDir) && \is_readable($defaultDir)) {
            $pems = [];

            foreach (\scandir($defaultDir) ?: [] as $file) {
                $path = $defaultDir . \DIRECTORY_SEPARATOR . $file;

                if (\is_file($path) && \is_readable($path)) {
                    $contents = \file_get_contents($path);

                    if ($contents !== false && \str_contains($contents, '-----BEGIN CERTIFICATE-----')) {
                        $pems[] = $contents;
                    }
                }
            }

            if ($pems !== []) {
                return new self($pems);
            }
        }

        throw new QuicException('No system CA certificates found');
    }

    public function validate(
        CertificateMessage $certificate,
        string $hostname,
        ?int $now = null,
        string $purpose = 'server',
        ?string $ocspResponseDer = null,
    ): void {
        if ($certificate->entries === []) {
            throw new QuicException('Certificate message has no entries');
        }

        $hostname = \strtolower(\rtrim(\trim($hostname), '.'));
        $trimmedHost = \trim($hostname);

        if ($trimmedHost === '' || \preg_match('/[\x00-\x20]/', $trimmedHost) === 1) {
            throw new InvalidArgumentException('Server hostname must not be empty or contain whitespace');
        }

        $leaf = self::parseCertificate(X509::pemFromDer($certificate->entries[0]->certificate));

        if (!self::matchesHostname($leaf['parsed'], $hostname)) {
            throw new QuicException('Server certificate does not match hostname: ' . $hostname);
        }

        $this->validateLeafAndChain($leaf, \array_slice($certificate->entries, 1), $now ?? \time(), $purpose, $ocspResponseDer);
    }

    public function validateChain(
        CertificateMessage $certificate,
        ?int $now = null,
        string $purpose = 'server',
        ?string $ocspResponseDer = null,
    ): void {
        if ($certificate->entries === []) {
            throw new QuicException('Certificate message has no entries');
        }

        $leaf = self::parseCertificate(X509::pemFromDer($certificate->entries[0]->certificate));
        $this->validateLeafAndChain($leaf, \array_slice($certificate->entries, 1), $now ?? \time(), $purpose, $ocspResponseDer);
    }

    /**
     * @param array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string} $leaf
     * @param list<\Renesans\Quic\Tls\CertificateEntry> $remainingEntries
     */
    /**
     * @param array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string} $leaf
     * @param list<\Renesans\Quic\Tls\CertificateEntry> $remainingEntries
     */
    private function validateLeafAndChain(
        array $leaf,
        array $remainingEntries,
        int $timestamp,
        string $purpose,
        ?string $ocspResponseDer,
    ): void {
        self::validateLeafPurpose($leaf, $purpose);
        $untrusted = [];

        foreach ($remainingEntries as $entry) {
            $untrusted[] = self::parseCertificate(X509::pemFromDer($entry->certificate));
        }

        $chain = [$leaf];
        $current = $leaf;
        $seen = [];

        for ($depth = 0; $depth < 10; $depth++) {
            $id = $current['id'];

            if (isset($seen[$id])) {
                throw new QuicException('Certificate chain contains a cycle');
            }

            $seen[$id] = true;
            self::assertValidTime($current, $timestamp);

            if (self::isTrusted($current, $this->trusted)) {
                $this->validateChainConstraints($chain, $ocspResponseDer);

                return;
            }

            $issuer = self::findVerifiedIssuer($current, [...$untrusted, ...$this->trusted]);

            if ($issuer === null) {
                throw new QuicException('Unable to build a trusted certificate chain');
            }

            if (!self::isCertificateAuthority($issuer)) {
                throw new QuicException('Certificate issuer is not a CA certificate');
            }

            if (!self::issuerKeyUsageAllowsSigning($issuer)) {
                throw new QuicException('Certificate issuer keyUsage does not allow certificate signing');
            }

            $chain[] = $issuer;

            if (self::isTrusted($issuer, $this->trusted)) {
                self::assertValidTime($issuer, $timestamp);
                $this->validateChainConstraints($chain, $ocspResponseDer);

                return;
            }

            $current = $issuer;
        }

        throw new QuicException('Certificate chain exceeds maximum depth');
    }

    /**
     * @param array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string} $leaf
     */
    private static function validateLeafPurpose(array $leaf, string $purpose): void
    {
        $extensions = $leaf['parsed']['extensions'] ?? [];

        if (!\is_array($extensions)) {
            return;
        }

        $keyUsage = $extensions['keyUsage'] ?? null;

        if (\is_string($keyUsage) && \stripos($keyUsage, 'Digital Signature') === false) {
            throw new QuicException('Certificate keyUsage does not allow digitalSignature');
        }

        $extendedKeyUsage = $extensions['extendedKeyUsage'] ?? null;

        if (\is_string($extendedKeyUsage) && $extendedKeyUsage !== '') {
            $required = $purpose === 'client'
                ? 'TLS Web Client Authentication'
                : 'TLS Web Server Authentication';

            if (\stripos($extendedKeyUsage, $required) === false) {
                throw new QuicException('Certificate extendedKeyUsage does not allow ' . $purpose . ' authentication');
            }
        }

    }

    /**
     * @param array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string} $issuer
     */
    private static function issuerKeyUsageAllowsSigning(array $issuer): bool
    {
        $extensions = $issuer['parsed']['extensions'] ?? [];

        if (!\is_array($extensions) || !isset($extensions['keyUsage']) || !\is_string($extensions['keyUsage'])) {
            return true;
        }

        return \stripos($extensions['keyUsage'], 'Certificate Sign') !== false;
    }

    /**
     * @param list<array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string}> $chain
     */
    private function validateChainConstraints(array $chain, ?string $ocspResponseDer): void
    {
        $leaf = $chain[0];

        if ($this->allowedPolicies !== []) {
            $extensions = $leaf['parsed']['extensions'] ?? [];
            $policies = \is_array($extensions) ? ($extensions['certificatePolicies'] ?? null) : null;

            if (!\is_string($policies)) {
                throw new QuicException('Certificate has no certificatePolicies extension');
            }

            $matched = false;

            foreach ($this->allowedPolicies as $policy) {
                if (\str_contains($policies, $policy)) {
                    $matched = true;
                    break;
                }
            }

            if (!$matched) {
                throw new QuicException('Certificate policy is not allowed');
            }
        }

        for ($index = 1; $index < \count($chain); $index++) {
            $pathLength = self::pathLengthConstraint($chain[$index]);

            if ($pathLength !== null && ($index - 1) > $pathLength) {
                throw new QuicException('Certificate pathLenConstraint exceeded');
            }
        }

        $leafDnsNames = self::dnsNames($leaf['parsed']);

        for ($index = 1; $index < \count($chain); $index++) {
            $extensions = $chain[$index]['parsed']['extensions'] ?? [];

            if (!\is_array($extensions) || !isset($extensions['nameConstraints']) || !\is_string($extensions['nameConstraints'])) {
                continue;
            }

            self::assertNameConstraints($extensions['nameConstraints'], $leafDnsNames);
        }

        $serial = self::normalizedSerial($leaf['parsed']);

        foreach ($this->crls as $crl) {
            if ($this->crlVerifiedByChain($crl, $chain)) {
                if ($crl->revokes($serial)) {
                    throw new QuicException('Certificate is revoked by CRL');
                }
            }
        }

        if ($ocspResponseDer !== null && $ocspResponseDer !== '') {
            $response = OcspResponse::fromDer($ocspResponseDer);

            if (!self::ocspVerifiedByChain($response, $chain)) {
                throw new QuicException('OCSP response signature is invalid');
            }

            if ($response->serialHex !== $serial) {
                throw new QuicException('OCSP response is for a different certificate serial');
            }

            if ($response->certStatus === 1) {
                throw new QuicException('Certificate is revoked by OCSP');
            }

            if ($response->certStatus !== 0) {
                throw new QuicException('Certificate status is unknown in OCSP response');
            }
        }
    }

    /**
     * @param array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string} $entry
     */
    private static function pathLengthConstraint(array $entry): ?int
    {
        $extensions = $entry['parsed']['extensions'] ?? [];
        $constraints = \is_array($extensions) ? ($extensions['basicConstraints'] ?? null) : null;

        if (!\is_string($constraints)) {
            return null;
        }

        if (\preg_match('/pathlen\s*:\s*(\d+)/i', $constraints, $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $parsed
     * @return list<string>
     */
    private static function dnsNames(array $parsed): array
    {
        $extensions = $parsed['extensions'] ?? [];
        $names = [];

        if (\is_array($extensions) && isset($extensions['subjectAltName']) && \is_string($extensions['subjectAltName'])) {
            foreach (\explode(',', $extensions['subjectAltName']) as $san) {
                $san = \trim($san);

                if (\str_starts_with($san, 'DNS:')) {
                    $names[] = \strtolower(\rtrim(\trim(\substr($san, 4)), '.'));
                }
            }
        }

        if ($names === []) {
            $subject = $parsed['subject'] ?? [];
            $commonName = \is_array($subject) ? ($subject['CN'] ?? null) : null;

            if (\is_string($commonName)) {
                $names[] = \strtolower(\rtrim(\trim($commonName), '.'));
            } elseif (\is_array($commonName)) {
                foreach ($commonName as $value) {
                    if (\is_string($value)) {
                        $names[] = \strtolower(\rtrim(\trim($value), '.'));
                    }
                }
            }
        }

        return $names;
    }

    /**
     * @param list<string> $dnsNames
     */
    private static function assertNameConstraints(string $constraints, array $dnsNames): void
    {
        $permitted = [];
        $excluded = [];
        $section = null;

        foreach (\preg_split('/\r\n|\r|\n/', $constraints) ?: [] as $line) {
            $line = \trim($line);

            if (\str_starts_with($line, 'Permitted:')) {
                $section = 'permitted';
                continue;
            }

            if (\str_starts_with($line, 'Excluded:')) {
                $section = 'excluded';
                continue;
            }

            if (\preg_match('/^DNS:(.+)$/i', $line, $matches) === 1) {
                $value = \strtolower(\rtrim(\trim($matches[1]), '.'));

                if ($section === 'permitted') {
                    $permitted[] = $value;
                } elseif ($section === 'excluded') {
                    $excluded[] = $value;
                }
            }
        }

        foreach ($dnsNames as $name) {
            foreach ($excluded as $constraint) {
                if (self::dnsConstraintMatches($constraint, $name)) {
                    throw new QuicException('Certificate DNS name violates excluded name constraint');
                }
            }

            if ($permitted !== []) {
                $allowed = false;

                foreach ($permitted as $constraint) {
                    if (self::dnsConstraintMatches($constraint, $name)) {
                        $allowed = true;
                        break;
                    }
                }

                if (!$allowed) {
                    throw new QuicException('Certificate DNS name violates permitted name constraint');
                }
            }
        }
    }

    private static function dnsConstraintMatches(string $constraint, string $hostname): bool
    {
        $leadingDot = \str_starts_with($constraint, '.');
        $suffix = $leadingDot ? \substr($constraint, 1) : $constraint;

        if ($suffix === '' || $hostname === '') {
            return false;
        }

        if ($leadingDot) {
            return \strlen($hostname) > \strlen($suffix) && \str_ends_with($hostname, '.' . $suffix);
        }

        return $hostname === $suffix || \str_ends_with($hostname, '.' . $suffix);
    }

    /**
     * @param list<array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string}> $chain
     */
    private function crlVerifiedByChain(CertificateRevocationList $crl, array $chain): bool
    {
        for ($index = 1; $index < \count($chain); $index++) {
            $publicKey = @\openssl_pkey_get_public($chain[$index]['pem']);

            if ($publicKey === false) {
                continue;
            }

            if (self::verifySignature($crl->tbsRaw, $crl->signature, $publicKey, $crl->signatureAlgorithmOidHex)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string}> $chain
     */
    private static function ocspVerifiedByChain(OcspResponse $response, array $chain): bool
    {
        for ($index = 1; $index < \count($chain); $index++) {
            $publicKey = @\openssl_pkey_get_public($chain[$index]['pem']);

            if ($publicKey === false) {
                continue;
            }

            if (self::verifySignature($response->tbsRaw, $response->signature, $publicKey, $response->signatureAlgorithmOidHex)) {
                return true;
            }
        }

        return false;
    }

    private static function verifySignature(string $data, string $signature, OpenSSLAsymmetricKey $publicKey, string $algorithmOidHex): bool
    {
        $algorithm = match (\strtolower($algorithmOidHex)) {
            '2a864886f70d01010b' => 'sha256',
            '2a864886f70d01010c' => 'sha384',
            '2a864886f70d01010d' => 'sha512',
            '2a8648ce3d040302' => 'sha256',
            '2a8648ce3d040303' => 'sha384',
            '2a8648ce3d040304' => 'sha512',
            '2b6570' => 0,
            default => null,
        };

        if ($algorithm === null) {
            return false;
        }

        $result = @\openssl_verify($data, $signature, $publicKey, $algorithm);

        if ($result === -1) {
            while (\openssl_error_string() !== false) {
            }
        }

        return $result === 1;
    }

    /**
     * @param array<string, mixed> $parsed
     */
    private static function normalizedSerial(array $parsed): string
    {
        $serial = $parsed['serialNumberHex'] ?? '';
        $hex = \strtolower(\is_string($serial) ? $serial : '');
        $hex = \ltrim($hex, '0');

        return $hex === '' ? '0' : $hex;
    }

    /**
     * @return list<string>
     */
    private static function splitCrlPem(string $pem): array
    {
        \preg_match_all('/-----BEGIN (?:X509 )?CRL-----.*?-----END (?:X509 )?CRL-----/s', $pem, $matches);

        return $matches[0];
    }

    /**
     * @return list<string>
     */
    private static function splitPem(string $pem): array
    {
        \preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $pem, $matches);

        return $matches[0];
    }

    /**
     * @return array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string}
     */
    private static function parseCertificate(string $pem): array
    {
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

        return [
            'cert' => $cert,
            'parsed' => $parsed,
            'pem' => $exportedPem,
            'id' => \hash('sha256', $exportedPem),
        ];
    }

    /**
     * @param array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string} $entry
     */
    private static function assertValidTime(array $entry, int $now): void
    {
        $from = $entry['parsed']['validFrom_time_t'] ?? null;
        $to = $entry['parsed']['validTo_time_t'] ?? null;

        if (!\is_int($from) || !\is_int($to) || $now < $from || $now > $to) {
            throw new QuicException('Certificate is not valid at the current time');
        }
    }

    /**
     * @param array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string} $entry
     * @param list<array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string}> $trusted
     */
    private static function isTrusted(array $entry, array $trusted): bool
    {
        foreach ($trusted as $candidate) {
            if ($candidate['id'] === $entry['id']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string} $certificate
     * @param list<array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string}> $candidates
     * @return array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string}|null
     */
    private static function findVerifiedIssuer(array $certificate, array $candidates): ?array
    {
        $issuerName = $certificate['parsed']['issuer'] ?? null;

        if (!\is_array($issuerName)) {
            return null;
        }

        foreach ($candidates as $candidate) {
            if ($candidate['id'] === $certificate['id']) {
                continue;
            }

            $subject = $candidate['parsed']['subject'] ?? null;

            if (!\is_array($subject) || $subject != $issuerName) {
                continue;
            }

            $publicKey = @\openssl_pkey_get_public($candidate['pem']);

            if ($publicKey === false) {
                continue;
            }

            if (@\openssl_x509_verify($certificate['cert'], $publicKey) === 1) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string} $entry
     */
    private static function isCertificateAuthority(array $entry): bool
    {
        $extensions = $entry['parsed']['extensions'] ?? [];
        $constraints = \is_array($extensions) ? ($extensions['basicConstraints'] ?? null) : null;

        if (!\is_string($constraints)) {
            return false;
        }

        return \str_contains(\strtoupper(\str_replace(' ', '', $constraints)), 'CA:TRUE');
    }

    /**
     * @param array<string, mixed> $parsed
     */
    private static function matchesHostname(array $parsed, string $hostname): bool
    {
        $names = [];
        $ips = [];
        $extensions = $parsed['extensions'] ?? [];

        if (\is_array($extensions) && isset($extensions['subjectAltName']) && \is_string($extensions['subjectAltName'])) {
            foreach (\explode(',', $extensions['subjectAltName']) as $san) {
                $san = \trim($san);

                if (\str_starts_with($san, 'DNS:')) {
                    $names[] = \strtolower(\rtrim(\trim(\substr($san, 4)), '.'));
                } elseif (\str_starts_with($san, 'IP Address:')) {
                    $ips[] = \trim(\substr($san, 11));
                } elseif (\str_starts_with($san, 'IP:')) {
                    $ips[] = \trim(\substr($san, 3));
                }
            }
        }

        $isIp = \filter_var($hostname, \FILTER_VALIDATE_IP) !== false;

        if ($isIp) {
            $packedHost = @\inet_pton($hostname);

            foreach ($ips as $ip) {
                $packedIp = @\inet_pton($ip);

                if ($packedHost !== false && $packedIp !== false && $packedHost === $packedIp) {
                    return true;
                }
            }

            if ($ips !== [] || $names !== []) {
                return false;
            }
        }

        if ($names !== []) {
            foreach ($names as $name) {
                if (self::matchesDnsPattern($name, $hostname)) {
                    return true;
                }
            }

            return false;
        }

        if ($ips !== []) {
            return false;
        }

        $subject = $parsed['subject'] ?? [];
        $commonName = \is_array($subject) ? ($subject['CN'] ?? null) : null;

        if (\is_string($commonName)) {
            return self::matchesDnsPattern(\strtolower(\rtrim(\trim($commonName), '.')), $hostname);
        }

        if (\is_array($commonName)) {
            foreach ($commonName as $value) {
                if (\is_string($value) && self::matchesDnsPattern(\strtolower(\rtrim(\trim($value), '.')), $hostname)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function matchesDnsPattern(string $pattern, string $hostname): bool
    {
        if ($pattern === '' || $hostname === '') {
            return false;
        }

        if ($pattern === $hostname) {
            return true;
        }

        if (!\str_starts_with($pattern, '*.') || \substr_count($pattern, '*') !== 1) {
            return false;
        }

        $suffix = \substr($pattern, 1);

        if (!\str_ends_with($hostname, $suffix)) {
            return false;
        }

        $prefix = \substr($hostname, 0, \strlen($hostname) - \strlen($suffix));

        return $prefix !== '' && !\str_contains($prefix, '.');
    }
}
