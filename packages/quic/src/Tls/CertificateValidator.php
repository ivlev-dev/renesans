<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\Internal\CertificateData;
use Renesans\Quic\Tls\Internal\CertificateRevocationList;
use Renesans\Quic\Tls\Internal\Der;
use Renesans\Quic\Tls\Internal\NameConstraints;
use Renesans\Quic\Tls\Internal\OcspResponse;
use Renesans\Quic\Tls\Internal\PolicyProcessor;
use Renesans\Quic\Tls\Internal\X500Name;

/**
 * X.509 trust store and chain/hostname validator for TLS 1.3 client handshakes.
 * Pure OpenSSL extension; no external CA bundle is required unless configured.
 */
final class CertificateValidator
{
    /** @var list<CertificateData> */
    private array $trusted = [];

    /** @var list<CertificateRevocationList> */
    private array $crls = [];

    /** @var list<string> */
    private array $allowedPolicies = [];

    /** @var (callable(string): (string|false|null))|null */
    private $revocationFetcher;

    private bool $strictRevocation;

    /** @var array<string, string|null> */
    private array $fetchedData = [];

    /**
     * @param list<string> $trustedCertificatesPem
     * @param list<string> $crlsPem
     * @param list<string> $allowedPolicies
     * @param (callable(string): (string|false|null))|null $revocationFetcher
     */
    public function __construct(
        array $trustedCertificatesPem,
        array $crlsPem = [],
        array $allowedPolicies = [],
        ?callable $revocationFetcher = null,
        bool $strictRevocation = false,
    ) {
        if ($trustedCertificatesPem === []) {
            throw new InvalidArgumentException('CertificateValidator requires at least one trusted certificate');
        }

        foreach ($trustedCertificatesPem as $pem) {
            foreach (self::splitPem($pem) as $certificatePem) {
                $this->trusted[] = CertificateData::fromPem($certificatePem);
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

        $this->revocationFetcher = $revocationFetcher;
        $this->strictRevocation = $strictRevocation;
    }

    /**
     * @param list<string> $crlsPem
     * @param list<string> $allowedPolicies
     * @param (callable(string): (string|false|null))|null $revocationFetcher
     */
    public static function fromPem(
        string $pem,
        array $crlsPem = [],
        array $allowedPolicies = [],
        ?callable $revocationFetcher = null,
        bool $strictRevocation = false,
    ): self {
        return new self([$pem], $crlsPem, $allowedPolicies, $revocationFetcher, $strictRevocation);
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

        $leaf = CertificateData::fromDer($certificate->entries[0]->certificate);

        if (!self::matchesHostname($leaf->parsed, $hostname)) {
            throw new QuicException('Server certificate does not match hostname: ' . $hostname);
        }

        $this->resetFetchCache();

        try {
            $this->validateLeafAndChain($leaf, \array_slice($certificate->entries, 1), $now ?? \time(), $purpose, $ocspResponseDer);
        } finally {
            $this->resetFetchCache();
        }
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

        $leaf = CertificateData::fromDer($certificate->entries[0]->certificate);
        $this->resetFetchCache();

        try {
            $this->validateLeafAndChain($leaf, \array_slice($certificate->entries, 1), $now ?? \time(), $purpose, $ocspResponseDer);
        } finally {
            $this->resetFetchCache();
        }
    }

    /**
     * @param list<CertificateEntry> $remainingEntries
     */
    private function validateLeafAndChain(
        CertificateData $leaf,
        array $remainingEntries,
        int $timestamp,
        string $purpose,
        ?string $ocspResponseDer,
    ): void {
        self::validateLeafPurpose($leaf, $purpose);
        $untrusted = [];

        foreach ($remainingEntries as $entry) {
            $untrusted[] = CertificateData::fromDer($entry->certificate);
        }

        $chain = [$leaf];
        $current = $leaf;
        $seen = [];

        for ($depth = 0; $depth < 10; $depth++) {
            $id = $current->id;

            if (isset($seen[$id])) {
                throw new QuicException('Certificate chain contains a cycle');
            }

            $seen[$id] = true;
            self::assertValidTime($current, $timestamp);

            if (self::isTrusted($current, $this->trusted)) {
                $this->validateChainConstraints($chain, $timestamp, $ocspResponseDer);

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
                $this->validateChainConstraints($chain, $timestamp, $ocspResponseDer);

                return;
            }

            $current = $issuer;
        }

        throw new QuicException('Certificate chain exceeds maximum depth');
    }

    private static function validateLeafPurpose(CertificateData $leaf, string $purpose): void
    {
        $extensions = $leaf->parsed['extensions'] ?? [];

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

    private static function issuerKeyUsageAllowsSigning(CertificateData $issuer): bool
    {
        $extensions = $issuer->parsed['extensions'] ?? [];

        if (!\is_array($extensions) || !isset($extensions['keyUsage']) || !\is_string($extensions['keyUsage'])) {
            return true;
        }

        return \stripos($extensions['keyUsage'], 'Certificate Sign') !== false;
    }

    private static function issuerKeyUsageAllowsCrlSigning(CertificateData $issuer): bool
    {
        $extensions = $issuer->parsed['extensions'] ?? [];

        if (!\is_array($extensions) || !isset($extensions['keyUsage']) || !\is_string($extensions['keyUsage'])) {
            return true;
        }

        return \stripos($extensions['keyUsage'], 'CRL Sign') !== false;
    }

    /**
     * @param list<CertificateData> $chain
     */
    private function validateChainConstraints(array $chain, int $timestamp, ?string $ocspResponseDer): void
    {
        $leaf = $chain[0];

        if ($this->allowedPolicies !== []) {
            PolicyProcessor::assertAllowed($chain, $this->allowedPolicies);
        }

        for ($index = 1; $index < \count($chain); $index++) {
            $pathLength = self::pathLengthConstraint($chain[$index]);

            if ($pathLength !== null && ($index - 1) > $pathLength) {
                throw new QuicException('Certificate pathLenConstraint exceeded');
            }
        }

        for ($index = 1; $index < \count($chain); $index++) {
            NameConstraints::assertSatisfied($chain[$index], $leaf);
        }

        $this->validateRevocation($chain, $leaf, $timestamp, $ocspResponseDer);
    }

    /**
     * @param list<CertificateData> $chain
     */
    private function validateRevocation(
        array $chain,
        CertificateData $leaf,
        int $timestamp,
        ?string $ocspResponseDer,
    ): void {
        $crls = $this->crls;
        $staticCrlCount = \count($crls);
        $urls = [];

        if ($this->revocationFetcher !== null) {
            foreach ([...$leaf->crlDistributionPointUris(), ...$leaf->freshestCrlUris()] as $url) {
                $urls[$url] = true;
            }

            foreach (\array_keys($urls) as $url) {
                $data = $this->fetchUrl($url);

                if ($data === null) {
                    continue;
                }

                foreach (self::parseCrlsFromData($data) as $crl) {
                    $crls[] = $crl;
                }
            }

            if ($this->strictRevocation && $urls !== [] && $staticCrlCount === 0 && \count($crls) === 0) {
                throw new QuicException('Unable to fetch CRL for certificate');
            }
        }

        $bases = [];
        $deltas = [];

        foreach ($crls as $index => $crl) {
            $isFetched = $index >= $staticCrlCount;
            $signer = self::resolveCrlSigner($crl, $chain);

            if ($signer === null) {
                if ($isFetched) {
                    throw new QuicException('Fetched CRL is not signed by the certificate issuer');
                }

                if (self::crlIssuerMatchesChain($crl, $chain)) {
                    throw new QuicException('CRL signature is invalid');
                }

                continue;
            }

            self::assertCrlFresh($crl, $timestamp, $isFetched || $this->strictRevocation);

            if ($crl->isDelta()) {
                $deltas[] = $crl;
            } else {
                $bases[] = $crl;
            }
        }

        $serial = self::normalizedSerial($leaf->parsed);

        foreach ($bases as $base) {
            $revoked = \array_fill_keys($base->revokedSerials, true);
            $applicableDeltas = [];

            foreach ($deltas as $delta) {
                if (
                    $base->crlNumber !== null
                    && $delta->deltaBaseCrlNumber === $base->crlNumber
                ) {
                    $applicableDeltas[] = $delta;
                }
            }

            \usort(
                $applicableDeltas,
                static fn (CertificateRevocationList $left, CertificateRevocationList $right): int => ($left->crlNumber ?? 0) <=> ($right->crlNumber ?? 0),
            );

            foreach ($applicableDeltas as $delta) {
                if (
                    $base->crlNumber !== null
                    && $delta->crlNumber !== null
                    && $delta->crlNumber <= $base->crlNumber
                ) {
                    throw new QuicException('Delta CRL number is not greater than base CRL number');
                }

                foreach ($delta->removedSerials as $removedSerial) {
                    unset($revoked[$removedSerial]);
                }

                foreach ($delta->revokedSerials as $revokedSerial) {
                    $revoked[$revokedSerial] = true;
                }
            }

            if (isset($revoked[$serial])) {
                throw new QuicException('Certificate is revoked by CRL');
            }
        }

        foreach ($deltas as $delta) {
            $matched = false;

            foreach ($bases as $base) {
                if ($base->crlNumber !== null && $delta->deltaBaseCrlNumber === $base->crlNumber) {
                    $matched = true;
                    break;
                }
            }

            if (!$matched) {
                throw new QuicException('Delta CRL base CRL is missing');
            }
        }

        $responseDer = $ocspResponseDer;

        if (
            ($responseDer === null || $responseDer === '')
            && $this->revocationFetcher !== null
            && \count($chain) > 1
        ) {
            $issuer = $chain[1];

            foreach ($leaf->ocspUris() as $uri) {
                $requestDer = self::buildOcspRequest($issuer, $leaf);
                $url = self::appendOcspRequest($uri, $requestDer);
                $data = $this->fetchUrl($url);

                if ($data === null || $data === '') {
                    continue;
                }

                $responseDer = $data;
                break;
            }

            if (($responseDer === null || $responseDer === '') && $this->strictRevocation && $leaf->ocspUris() !== []) {
                throw new QuicException('Unable to fetch OCSP response');
            }
        }

        if ($responseDer !== null && $responseDer !== '') {
            $response = OcspResponse::fromDer($responseDer);
            $this->validateOcspResponse($response, $leaf, $chain, $timestamp);
        }
    }

    /**
     * @param list<CertificateData> $chain
     */
    private static function resolveCrlSigner(CertificateRevocationList $crl, array $chain): ?CertificateData
    {
        $issuerHasRdns = X500Name::hasRdns($crl->issuerDer);

        for ($index = 1; $index < \count($chain); $index++) {
            $candidate = $chain[$index];

            if ($issuerHasRdns && !X500Name::equals($crl->issuerDer, $candidate->subjectDer)) {
                continue;
            }

            if (!self::issuerKeyUsageAllowsCrlSigning($candidate)) {
                continue;
            }

            try {
                $publicKey = $candidate->publicKey();
            } catch (QuicException) {
                continue;
            }

            if (self::verifySignature($crl->tbsRaw, $crl->signature, $publicKey, $crl->signatureAlgorithmOidHex)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param list<CertificateData> $chain
     */
    private static function crlIssuerMatchesChain(CertificateRevocationList $crl, array $chain): bool
    {
        if (!X500Name::hasRdns($crl->issuerDer)) {
            return false;
        }

        for ($index = 1; $index < \count($chain); $index++) {
            if (X500Name::equals($crl->issuerDer, $chain[$index]->subjectDer)) {
                return true;
            }
        }

        return false;
    }

    private static function assertCrlFresh(CertificateRevocationList $crl, int $now, bool $requireNextUpdate): void
    {
        if ($crl->thisUpdate === null) {
            throw new QuicException('CRL has no thisUpdate');
        }

        if ($now < $crl->thisUpdate) {
            throw new QuicException('CRL is not yet valid');
        }

        if ($crl->nextUpdate !== null && $now > $crl->nextUpdate) {
            throw new QuicException('CRL has expired');
        }

        if ($crl->nextUpdate === null && $requireNextUpdate) {
            throw new QuicException('CRL has no nextUpdate');
        }
    }

    /**
     * @param list<CertificateData> $chain
     */
    private function validateOcspResponse(
        OcspResponse $response,
        CertificateData $leaf,
        array $chain,
        int $now,
    ): void {
        if ($response->producedAt === null || $response->thisUpdate === null) {
            throw new QuicException('OCSP response is missing validity timestamps');
        }

        if ($response->producedAt > $now) {
            throw new QuicException('OCSP response producedAt is in the future');
        }

        if ($response->thisUpdate > $now) {
            throw new QuicException('OCSP response thisUpdate is in the future');
        }

        if ($response->nextUpdate !== null && $now > $response->nextUpdate) {
            throw new QuicException('OCSP response has expired');
        }

        if ($response->nextUpdate === null && $this->strictRevocation) {
            throw new QuicException('OCSP response has no nextUpdate');
        }

        $serial = self::normalizedSerial($leaf->parsed);

        if ($response->serialHex !== $serial) {
            throw new QuicException('OCSP response is for a different certificate serial');
        }

        if (\count($chain) > 1) {
            $issuer = $chain[1];
            $digest = self::ocspDigestAlgorithm($response->hashAlgorithmOidHex);

            if ($digest !== null) {
                $expectedNameHash = \hash($digest, $issuer->subjectDer, true);
                $expectedKeyHash = \hash($digest, $issuer->publicKeyBits, true);

                if (
                    !\hash_equals($expectedNameHash, $response->issuerNameHash)
                    || !\hash_equals($expectedKeyHash, $response->issuerKeyHash)
                ) {
                    throw new QuicException('OCSP CertID does not match issuer');
                }
            }
        }

        self::verifyOcspAuthorization($response, $chain, $now);

        if ($response->certStatus === 1) {
            throw new QuicException('Certificate is revoked by OCSP');
        }

        if ($response->certStatus !== 0) {
            throw new QuicException('Certificate status is unknown in OCSP response');
        }
    }

    /**
     * @param list<CertificateData> $chain
     */
    private static function verifyOcspAuthorization(OcspResponse $response, array $chain, int $now): void
    {
        $issuer = $chain[1] ?? null;

        if ($issuer !== null) {
            try {
                $publicKey = $issuer->publicKey();

                if (
                    self::verifySignature($response->tbsRaw, $response->signature, $publicKey, $response->signatureAlgorithmOidHex)
                    && self::responderIdMatches($response, $issuer, true)
                ) {
                    return;
                }
            } catch (QuicException) {
            }
        }

        if ($response->certificatesDer === []) {
            throw new QuicException('OCSP response signature is invalid');
        }

        $sawResponderMismatch = false;
        $sawMissingEku = false;
        $sawExpiredCertificate = false;
        $sawWrongIssuer = false;

        foreach ($response->certificatesDer as $certificateDer) {
            try {
                $candidate = CertificateData::fromDer($certificateDer);
            } catch (QuicException) {
                continue;
            }

            if (!self::responderIdMatches($response, $candidate, false)) {
                $sawResponderMismatch = true;
                continue;
            }

            if (!$candidate->hasExtendedKeyUsage(CertificateData::OID_OCSP_SIGNING)) {
                $sawMissingEku = true;
                continue;
            }

            try {
                self::assertValidTime($candidate, $now);
            } catch (QuicException) {
                $sawExpiredCertificate = true;
                continue;
            }

            if (self::findVerifiedIssuer($candidate, \array_slice($chain, 1)) === null) {
                $sawWrongIssuer = true;
                continue;
            }

            try {
                $publicKey = $candidate->publicKey();
            } catch (QuicException) {
                continue;
            }

            if (self::verifySignature($response->tbsRaw, $response->signature, $publicKey, $response->signatureAlgorithmOidHex)) {
                return;
            }
        }

        if ($sawMissingEku) {
            throw new QuicException('OCSP responder certificate is missing id-kp-OCSPSigning extendedKeyUsage');
        }

        if ($sawExpiredCertificate) {
            throw new QuicException('OCSP responder certificate is not valid at the current time');
        }

        if ($sawWrongIssuer) {
            throw new QuicException('OCSP responder certificate is not issued by the certificate issuer');
        }

        if ($sawResponderMismatch) {
            throw new QuicException('OCSP responderID does not match responder certificate');
        }

        throw new QuicException('OCSP response signature is invalid');
    }

    private static function responderIdMatches(OcspResponse $response, CertificateData $certificate, bool $allowEmptyByName): bool
    {
        if ($response->responderNameType === 'byKey') {
            if ($response->responderKeyHash === null) {
                return false;
            }

            return \hash_equals(\sha1($certificate->publicKeyBits, true), $response->responderKeyHash);
        }

        if ($response->responderNameType === 'byName') {
            if ($response->responderNameDer === null) {
                return false;
            }

            if ($allowEmptyByName && $response->responderNameDer === "\x30\x00") {
                return true;
            }

            return X500Name::equals($response->responderNameDer, $certificate->subjectDer);
        }

        return false;
    }

    private static function ocspDigestAlgorithm(string $hashAlgorithmOidHex): ?string
    {
        return match (\strtolower($hashAlgorithmOidHex)) {
            '2b0e03021a' => 'sha1',
            '608648016503040204' => 'sha224',
            '608648016503040201' => 'sha256',
            '608648016503040202' => 'sha384',
            '608648016503040203' => 'sha512',
            default => null,
        };
    }

    private static function buildOcspRequest(CertificateData $issuer, CertificateData $leaf): string
    {
        $nameHash = \sha1($issuer->subjectDer, true);
        $keyHash = \sha1($issuer->publicKeyBits, true);
        $serialBytes = self::serialToDerIntegerBytes(self::normalizedSerial($leaf->parsed));
        $sha1AlgorithmIdentifier = self::der(
            0x30,
            self::der(0x06, (string) \hex2bin('2b0e03021a')) . self::der(0x05, ''),
        );
        $certId = self::der(
            0x30,
            $sha1AlgorithmIdentifier
            . self::der(0x04, $nameHash)
            . self::der(0x04, $keyHash)
            . self::der(0x02, $serialBytes),
        );
        $tbsRequest = self::der(0x30, self::der(0x30, $certId));

        return self::der(0x30, $tbsRequest);
    }

    private static function serialToDerIntegerBytes(string $normalizedHex): string
    {
        $hex = \strlen($normalizedHex) % 2 === 0 ? $normalizedHex : '0' . $normalizedHex;
        $bytes = \hex2bin($hex);

        if ($bytes === false) {
            $bytes = "\x00";
        }

        $bytes = \ltrim($bytes, "\x00");

        if ($bytes === '') {
            $bytes = "\x00";
        }

        if ((\ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }

        return $bytes;
    }

    private static function appendOcspRequest(string $uri, string $requestDer): string
    {
        $encoded = \rawurlencode(\base64_encode($requestDer));

        return \rtrim($uri, '/') . '/' . $encoded;
    }

    private static function der(int $tag, string $value): string
    {
        $length = \strlen($value);

        if ($length < 128) {
            return \pack('C', $tag) . \pack('C', $length) . $value;
        }

        $lengthBytes = \ltrim(\pack('N', $length), "\0");

        return \pack('C', $tag) . \pack('C', 0x80 | \strlen($lengthBytes)) . $lengthBytes . $value;
    }

    /**
     * @return list<CertificateRevocationList>
     */
    private static function parseCrlsFromData(string $data): array
    {
        $pemBlocks = self::splitCrlPem($data);

        if ($pemBlocks !== []) {
            return \array_map(
                static fn (string $pem): CertificateRevocationList => CertificateRevocationList::fromPem($pem),
                $pemBlocks,
            );
        }

        if (\str_starts_with($data, "\x30")) {
            return [CertificateRevocationList::fromDer($data)];
        }

        throw new QuicException('Invalid CRL data');
    }

    private function fetchUrl(string $url): ?string
    {
        if (\array_key_exists($url, $this->fetchedData)) {
            return $this->fetchedData[$url];
        }

        if ($this->revocationFetcher === null) {
            return null;
        }

        try {
            $result = ($this->revocationFetcher)($url);
        } catch (\Throwable) {
            $result = null;
        }

        if (!\is_string($result) || $result === '') {
            $this->fetchedData[$url] = null;

            return null;
        }

        $this->fetchedData[$url] = $result;

        return $result;
    }

    private function resetFetchCache(): void
    {
        $this->fetchedData = [];
    }

    private static function pathLengthConstraint(CertificateData $entry): ?int
    {
        $extensions = $entry->parsed['extensions'] ?? [];
        $constraints = \is_array($extensions) ? ($extensions['basicConstraints'] ?? null) : null;

        if (!\is_string($constraints)) {
            return null;
        }

        if (\preg_match('/pathlen\s*:\s*(\d+)/i', $constraints, $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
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
        if (\preg_match_all('/-----BEGIN (?:X509 )?CRL-----.*?-----END (?:X509 )?CRL-----/s', $pem, $matches) === false) {
            return [];
        }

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

    private static function assertValidTime(CertificateData $entry, int $now): void
    {
        $from = $entry->parsed['validFrom_time_t'] ?? null;
        $to = $entry->parsed['validTo_time_t'] ?? null;

        if (!\is_int($from) || !\is_int($to) || $now < $from || $now > $to) {
            throw new QuicException('Certificate is not valid at the current time');
        }
    }

    /**
     * @param list<CertificateData> $trusted
     */
    private static function isTrusted(CertificateData $entry, array $trusted): bool
    {
        foreach ($trusted as $candidate) {
            if ($candidate->id === $entry->id) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<CertificateData> $candidates
     */
    private static function findVerifiedIssuer(CertificateData $certificate, array $candidates): ?CertificateData
    {
        $issuerName = $certificate->parsed['issuer'] ?? null;

        if (!\is_array($issuerName)) {
            return null;
        }

        foreach ($candidates as $candidate) {
            if ($candidate->id === $certificate->id) {
                continue;
            }

            $subject = $candidate->parsed['subject'] ?? null;

            if (!\is_array($subject) || $subject != $issuerName) {
                continue;
            }

            try {
                $publicKey = $candidate->publicKey();
            } catch (QuicException) {
                continue;
            }

            if (@\openssl_x509_verify($certificate->cert, $publicKey) === 1) {
                return $candidate;
            }
        }

        return null;
    }

    private static function isCertificateAuthority(CertificateData $entry): bool
    {
        $extensions = $entry->parsed['extensions'] ?? [];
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
