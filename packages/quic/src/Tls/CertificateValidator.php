<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use OpenSSLCertificate;
use Renesans\Quic\QuicException;

/**
 * X.509 trust store and chain/hostname validator for TLS 1.3 client handshakes.
 * Pure OpenSSL extension; no external CA bundle is required unless configured.
 */
final class CertificateValidator
{
    /** @var list<array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string}> */
    private array $trusted = [];

    /**
     * @param list<string> $trustedCertificatesPem
     */
    public function __construct(array $trustedCertificatesPem)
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
    }

    public static function fromPem(string $pem): self
    {
        return new self([$pem]);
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

    public function validate(CertificateMessage $certificate, string $hostname, ?int $now = null): void
    {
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

        $this->validateLeafAndChain($leaf, \array_slice($certificate->entries, 1), $now ?? \time());
    }

    public function validateChain(CertificateMessage $certificate, ?int $now = null): void
    {
        if ($certificate->entries === []) {
            throw new QuicException('Certificate message has no entries');
        }

        $leaf = self::parseCertificate(X509::pemFromDer($certificate->entries[0]->certificate));
        $this->validateLeafAndChain($leaf, \array_slice($certificate->entries, 1), $now ?? \time());
    }

    /**
     * @param array{cert: OpenSSLCertificate, parsed: array<string, mixed>, pem: string, id: string} $leaf
     * @param list<\Renesans\Quic\Tls\CertificateEntry> $remainingEntries
     */
    private function validateLeafAndChain(array $leaf, array $remainingEntries, int $timestamp): void
    {
        $untrusted = [];

        foreach ($remainingEntries as $entry) {
            $untrusted[] = self::parseCertificate(X509::pemFromDer($entry->certificate));
        }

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
                return;
            }

            $issuer = self::findVerifiedIssuer($current, [...$untrusted, ...$this->trusted]);

            if ($issuer === null) {
                throw new QuicException('Unable to build a trusted certificate chain');
            }

            if (!self::isCertificateAuthority($issuer)) {
                throw new QuicException('Certificate issuer is not a CA certificate');
            }

            if (self::isTrusted($issuer, $this->trusted)) {
                self::assertValidTime($issuer, $timestamp);

                return;
            }

            $current = $issuer;
        }

        throw new QuicException('Certificate chain exceeds maximum depth');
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
