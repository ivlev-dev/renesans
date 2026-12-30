<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\Internal\CertificateData;
use Renesans\Quic\Tls\Internal\CertificateRevocationList;
use Renesans\Quic\Tls\Internal\Der;
use Renesans\Quic\Tls\Internal\FetchUrlPolicy;
use Renesans\Quic\Tls\Internal\NameConstraints;
use Renesans\Quic\Tls\Internal\OcspRequest;
use Renesans\Quic\Tls\Internal\OcspResponse;
use Renesans\Quic\Tls\Internal\PolicyProcessor;
use Renesans\Quic\Tls\Internal\RevocationCache;
use Renesans\Quic\Tls\Internal\RevocationTransport;
use Renesans\Quic\Tls\Internal\X500Name;

/**
 * X.509 trust store and chain/hostname validator for TLS 1.3 client handshakes.
 * Pure OpenSSL extension; no external CA bundle is required unless configured.
 */
final class CertificateValidator
{
    private const int MAX_CERTIFICATE_ENTRIES = 16;
    private const int MAX_CERTIFICATE_BYTES = 65_536;
    private const int MAX_CHAIN_BYTES = 262_144;
    private const int MAX_AIA_FETCHES = 5;
    private const int MAX_CRL_FETCHES_PER_CERTIFICATE = 8;
    private const int MAX_OCSP_FETCHES_PER_CERTIFICATE = 4;
    private const int MAX_TOTAL_FETCH_ATTEMPTS = 32;
    private const int MAX_FETCH_RESPONSE_BYTES = 4_194_304;
    private const int MAX_REVOCATION_CACHE_TTL = 86400;
    private const int DEFAULT_REVOCATION_CACHE_TTL = 300;
    private const int DEFAULT_AIA_CACHE_TTL = 3600;

    /** @var array<string, true> Supported/understood X.509 extension OIDs. */
    private const array SUPPORTED_EXTENSION_OIDS = [
        CertificateData::EXT_SUBJECT_ALT_NAME => true,
        CertificateData::EXT_BASIC_CONSTRAINTS => true,
        CertificateData::EXT_KEY_USAGE => true,
        CertificateData::EXT_EXTENDED_KEY_USAGE => true,
        CertificateData::EXT_NAME_CONSTRAINTS => true,
        CertificateData::EXT_CERTIFICATE_POLICIES => true,
        CertificateData::EXT_POLICY_MAPPINGS => true,
        CertificateData::EXT_POLICY_CONSTRAINTS => true,
        CertificateData::EXT_INHIBIT_ANY_POLICY => true,
        CertificateData::EXT_CRL_DISTRIBUTION_POINTS => true,
        CertificateData::EXT_FRESHEST_CRL => true,
        CertificateData::EXT_AUTHORITY_INFO_ACCESS => true,
        CertificateData::EXT_SUBJECT_KEY_IDENTIFIER => true,
        CertificateData::EXT_AUTHORITY_KEY_IDENTIFIER => true,
    ];

    /** @var list<CertificateData> */
    private array $trusted = [];

    /** @var array<string, true> */
    private array $trustedIds = [];

    /** @var list<CertificateRevocationList> */
    private array $crls = [];

    /** @var list<string> */
    private array $allowedPolicies = [];

    /** @var (callable(string): (string|false|null))|RevocationTransport|null */
    private $revocationFetcher;

    private bool $strictRevocation;

    private ?RevocationCache $revocationCache;

    private bool $allowCommonNameFallback;

    private bool $allowInsecureRevocationUrls;

    private int $totalFetchAttempts = 0;

    /** @var array<string, string|null> */
    private array $fetchedData = [];

    /** @var array<string, true> */
    private array $aiaFetchedUrls = [];

    /** @var array<string, true> */
    private array $aiaAttemptedCertificates = [];

    private int $aiaFetchAttempts = 0;

    /** @var array<string, bool> */
    private static array $issuerSignatureCache = [];

    /**
     * @param list<string> $trustedCertificatesPem
     * @param list<string> $crlsPem
     * @param list<string> $allowedPolicies
     * @param (callable(string): (string|false|null))|RevocationTransport|null $revocationFetcher
     */
    public function __construct(
        array $trustedCertificatesPem,
        array $crlsPem = [],
        array $allowedPolicies = [],
        callable|RevocationTransport|null $revocationFetcher = null,
        bool $strictRevocation = false,
        ?RevocationCache $revocationCache = null,
        bool $allowCommonNameFallback = false,
        bool $allowInsecureRevocationUrls = false,
    ) {
        if ($trustedCertificatesPem === []) {
            throw new InvalidArgumentException('CertificateValidator requires at least one trusted certificate');
        }

        foreach ($trustedCertificatesPem as $pem) {
            foreach (self::splitPem($pem) as $certificatePem) {
                $certificate = CertificateData::fromPem($certificatePem);
                $this->trusted[] = $certificate;
                $this->trustedIds[$certificate->id] = true;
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
        $this->revocationCache = $revocationCache;
        $this->allowCommonNameFallback = $allowCommonNameFallback;
        $this->allowInsecureRevocationUrls = $allowInsecureRevocationUrls;
    }

    /**
     * @param list<string> $crlsPem
     * @param list<string> $allowedPolicies
     * @param (callable(string): (string|false|null))|RevocationTransport|null $revocationFetcher
     */
    public static function fromPem(
        string $pem,
        array $crlsPem = [],
        array $allowedPolicies = [],
        callable|RevocationTransport|null $revocationFetcher = null,
        bool $strictRevocation = false,
        ?RevocationCache $revocationCache = null,
        bool $allowCommonNameFallback = false,
        bool $allowInsecureRevocationUrls = false,
    ): self {
        return new self(
            [$pem],
            $crlsPem,
            $allowedPolicies,
            $revocationFetcher,
            $strictRevocation,
            $revocationCache,
            $allowCommonNameFallback,
            $allowInsecureRevocationUrls,
        );
    }

    public static function fromFile(
        string $path,
        bool $allowCommonNameFallback = false,
        bool $allowInsecureRevocationUrls = false,
    ): self {
        if (!\is_file($path) || !\is_readable($path)) {
            throw new InvalidArgumentException('Trust certificate file is not readable: ' . $path);
        }

        $contents = \file_get_contents($path);

        if ($contents === false) {
            throw new InvalidArgumentException('Failed to read trust certificate file: ' . $path);
        }

        return new self([$contents], allowCommonNameFallback: $allowCommonNameFallback, allowInsecureRevocationUrls: $allowInsecureRevocationUrls);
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
        self::assertCertificateMessageLimits($certificate);

        $hostname = \strtolower(\rtrim(\trim($hostname), '.'));
        $trimmedHost = \trim($hostname);

        if ($trimmedHost === '' || \preg_match('/[\x00-\x20]/', $trimmedHost) === 1) {
            throw new InvalidArgumentException('Server hostname must not be empty or contain whitespace');
        }

        $leaf = CertificateData::fromDer($certificate->entries[0]->certificate);

        if (!$this->matchesHostname($leaf, $hostname)) {
            throw new QuicException('Server certificate does not match hostname: ' . $hostname);
        }

        $this->resetFetchCache();

        try {
            $this->validateLeafAndChain(
                $leaf,
                \count($certificate->entries) > 1 ? \array_slice($certificate->entries, 1) : [],
                $now ?? \time(),
                $purpose,
                $ocspResponseDer,
            );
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
        self::assertCertificateMessageLimits($certificate);

        $leaf = CertificateData::fromDer($certificate->entries[0]->certificate);
        $this->resetFetchCache();

        try {
            $this->validateLeafAndChain(
                $leaf,
                \count($certificate->entries) > 1 ? \array_slice($certificate->entries, 1) : [],
                $now ?? \time(),
                $purpose,
                $ocspResponseDer,
            );
        } finally {
            $this->resetFetchCache();
        }
    }

    private static function assertCertificateMessageLimits(CertificateMessage $certificate): void
    {
        $count = \count($certificate->entries);

        if ($count === 0) {
            throw new QuicException('Certificate message has no entries');
        }

        if ($count > self::MAX_CERTIFICATE_ENTRIES) {
            throw new QuicException('Certificate message contains too many entries');
        }

        $total = 0;

        foreach ($certificate->entries as $entry) {
            $length = \strlen($entry->certificate);

            if ($length === 0 || $length > self::MAX_CERTIFICATE_BYTES) {
                throw new QuicException('Certificate entry size is out of range');
            }

            $total += $length;

            if ($total > self::MAX_CHAIN_BYTES) {
                throw new QuicException('Certificate chain exceeds maximum total size');
            }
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
            self::assertCriticalExtensionsSupported($current);

            if ($this->isTrusted($current)) {
                $this->validateChainConstraints($chain, $timestamp, $ocspResponseDer);

                return;
            }

            $issuer = self::findVerifiedIssuer($current, $untrusted, $this->trusted);

            if ($issuer === null) {
                $fetchedIssuers = $this->fetchAiaIssuers($current);

                if ($fetchedIssuers !== []) {
                    $knownIds = $this->trustedIds;

                    foreach ($untrusted as $candidate) {
                        $knownIds[$candidate->id] = true;
                    }

                    foreach ($fetchedIssuers as $candidate) {
                        if (!isset($knownIds[$candidate->id])) {
                            $untrusted[] = $candidate;
                            $knownIds[$candidate->id] = true;
                        }
                    }

                    $issuer = self::findVerifiedIssuer($current, $untrusted, $this->trusted);
                }
            }

            if ($issuer === null) {
                throw new QuicException('Unable to build a trusted certificate chain');
            }

            self::assertCriticalExtensionsSupported($issuer);

            if (!self::isCertificateAuthority($issuer)) {
                throw new QuicException('Certificate issuer is not a CA certificate');
            }

            if (!self::issuerKeyUsageAllowsSigning($issuer)) {
                throw new QuicException('Certificate issuer keyUsage does not allow certificate signing');
            }

            $chain[] = $issuer;

            if ($this->isTrusted($issuer)) {
                self::assertValidTime($issuer, $timestamp);
                $this->validateChainConstraints($chain, $timestamp, $ocspResponseDer);

                return;
            }

            $current = $issuer;
        }

        throw new QuicException('Certificate chain exceeds maximum depth');
    }

    private static function assertCriticalExtensionsSupported(CertificateData $certificate): void
    {
        foreach ($certificate->criticalOids as $oid) {
            if (!isset(self::SUPPORTED_EXTENSION_OIDS[$oid])) {
                throw new QuicException('Unsupported critical certificate extension: ' . $oid);
            }
        }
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
        PolicyProcessor::assertAllowed($chain, $this->allowedPolicies);

        for ($index = 1; $index < \count($chain); $index++) {
            $pathLength = self::pathLengthConstraint($chain[$index]);

            if ($pathLength !== null && ($index - 1) > $pathLength) {
                throw new QuicException('Certificate pathLenConstraint exceeded');
            }
        }

        for ($index = 1; $index < \count($chain); $index++) {
            for ($subjectIndex = 0; $subjectIndex < $index; $subjectIndex++) {
                $subject = $chain[$subjectIndex];

                if ($subjectIndex > 0
                    && $subject->subjectDer === $subject->issuerDer) {
                    continue;
                }

                NameConstraints::assertSatisfied($chain[$index], $subject);
            }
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
        $staticCrlCount = \count($this->crls);
        $canFetch = $this->revocationFetcher !== null || $this->revocationCache !== null;

        if (!$this->strictRevocation
            && $staticCrlCount === 0
            && !$canFetch
            && ($ocspResponseDer === null || $ocspResponseDer === '')) {
            return;
        }

        /** @var list<array{key: string, value: string, ttl: int}> $pendingCaches */
        $pendingCaches = [];
        $chainCount = \count($chain);

        for ($subjectIndex = 0; $subjectIndex < $chainCount - 1; $subjectIndex++) {
            $subject = $chain[$subjectIndex];
            $issuer = $chain[$subjectIndex + 1];
            $isLeaf = $subjectIndex === 0;
            $crls = $this->collectCrls($subject, $timestamp, $staticCrlCount, $canFetch, $pendingCaches);
            $classified = $this->classifyCrls($crls, $issuer, $timestamp, $staticCrlCount);
            $this->assertNotRevokedByCrls($classified['bases'], $classified['deltas'], $subject);
            $responseDer = $isLeaf ? $ocspResponseDer : null;
            $responseDer = $this->fetchOcspIfNeeded($subject, $issuer, $responseDer, $timestamp, $canFetch, $pendingCaches);

            if ($this->strictRevocation
                && $classified['bases'] === []
                && ($responseDer === null || $responseDer === '')) {
                throw new QuicException('Strict revocation requires a fresh applicable CRL or OCSP response');
            }

            if ($responseDer !== null && $responseDer !== '') {
                $response = OcspResponse::fromDer($responseDer);
                $this->validateOcspResponse($response, $subject, \array_slice($chain, $subjectIndex), $timestamp);
            }
        }

        foreach ($pendingCaches as $pendingCache) {
            $this->cachePut($pendingCache['key'], $pendingCache['value'], $pendingCache['ttl']);
        }
    }

    /**
     * @param list<array{key: string, value: string, ttl: int}> $pendingCaches
     * @return list<CertificateRevocationList>
     */
    private function collectCrls(
        CertificateData $subject,
        int $timestamp,
        int $staticCrlCount,
        bool $canFetch,
        array &$pendingCaches,
    ): array {
        $crls = $this->crls;

        if (!$canFetch) {
            return $crls;
        }

        $rawUrls = [...$subject->crlDistributionPointUris(), ...$subject->freshestCrlUris()];
        $urls = [];

        foreach ($rawUrls as $url) {
            if ($this->isUrlAllowedForFetch($url)) {
                $urls[$url] = true;
            }
        }

        $fetchCount = 0;

        foreach (\array_keys($urls) as $url) {
            if ($fetchCount >= self::MAX_CRL_FETCHES_PER_CERTIFICATE) {
                break;
            }

            $fetchCount++;
            $fetched = $this->fetchCrls($url, $timestamp);

            foreach ($fetched['crls'] as $crl) {
                $crls[] = $crl;
            }

            if ($fetched['pendingCache'] !== null) {
                $pendingCaches[] = $fetched['pendingCache'];
            }
        }

        return $crls;
    }

    /**
     * @param list<CertificateRevocationList> $crls
     * @return array{bases: list<CertificateRevocationList>, deltas: list<CertificateRevocationList>}
     */
    private function classifyCrls(
        array $crls,
        CertificateData $issuer,
        int $timestamp,
        int $staticCrlCount,
    ): array {
        $bases = [];
        $deltas = [];

        foreach ($crls as $index => $crl) {
            $isFetched = $index >= $staticCrlCount;
            $signer = self::resolveCrlSigner($crl, $issuer);

            if ($signer === null) {
                if ($isFetched) {
                    throw new QuicException('Fetched CRL is not signed by the certificate issuer');
                }

                if (self::crlIssuerMatchesIssuer($crl, $issuer)) {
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

        return ['bases' => $bases, 'deltas' => $deltas];
    }

    /**
     * @param list<CertificateRevocationList> $bases
     * @param list<CertificateRevocationList> $deltas
     */
    private function assertNotRevokedByCrls(array $bases, array $deltas, CertificateData $subject): void
    {
        $serial = self::normalizedSerial($subject->parsed);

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
    }

    /**
     * @param list<array{key: string, value: string, ttl: int}> $pendingCaches
     */
    private function fetchOcspIfNeeded(
        CertificateData $subject,
        CertificateData $issuer,
        ?string $responseDer,
        int $timestamp,
        bool $canFetch,
        array &$pendingCaches,
    ): ?string {
        $ocspUris = $subject->ocspUris();

        if (($responseDer !== null && $responseDer !== '') || !$canFetch || $ocspUris === []) {
            return $responseDer;
        }

        $requestDer = OcspRequest::build($issuer, $subject);
        $ocspAttempts = 0;

        foreach ($ocspUris as $uri) {
            if (!$this->isUrlAllowedForFetch($uri)) {
                continue;
            }

            if ($ocspAttempts >= self::MAX_OCSP_FETCHES_PER_CERTIFICATE) {
                break;
            }

            $ocspAttempts++;
            $fetched = $this->fetchOcspResponse($uri, $issuer, $subject, $requestDer, $timestamp);
            $responseDer = $fetched['responseDer'];

            if ($responseDer !== null && $responseDer !== '') {
                if ($fetched['pendingCache'] !== null) {
                    $pendingCaches[] = $fetched['pendingCache'];
                }

                break;
            }
        }

        if (($responseDer === null || $responseDer === '') && $this->strictRevocation) {
            throw new QuicException('Unable to fetch OCSP response');
        }

        return $responseDer;
    }

    /**
     * @return array{
     *     crls: list<CertificateRevocationList>,
     *     pendingCache: array{key: string, value: string, ttl: int}|null
     * }
     */
    private function fetchCrls(string $url, int $timestamp): array
    {
        $cacheKey = 'crl:' . $url;
        $cached = $this->cachedGet($cacheKey);

        if ($cached !== null) {
            try {
                $crls = self::parseCrlsFromData($cached);
            } catch (QuicException) {
                $crls = [];
            }

            if ($crls !== [] && self::isCrlCollectionFresh($crls, $timestamp)) {
                return ['crls' => $crls, 'pendingCache' => null];
            }
        }

        $data = $this->fetchUrl($url);

        if ($data === null) {
            return ['crls' => [], 'pendingCache' => null];
        }

        $crls = self::parseCrlsFromData($data);
        $ttl = self::crlCacheTtl($crls);

        return [
            'crls' => $crls,
            'pendingCache' => $ttl > 0 ? ['key' => $cacheKey, 'value' => $data, 'ttl' => $ttl] : null,
        ];
    }

    /**
     * @return array{
     *     responseDer: string|null,
     *     pendingCache: array{key: string, value: string, ttl: int}|null
     * }
     */
    private function fetchOcspResponse(
        string $uri,
        CertificateData $issuer,
        CertificateData $leaf,
        string $requestDer,
        int $timestamp,
    ): array {
        $cacheKey = 'ocsp:' . $uri . ':' . \hash('sha256', $issuer->id . ':' . $leaf->id);
        $cached = $this->cachedGet($cacheKey);

        if ($cached !== null) {
            try {
                $response = OcspResponse::fromDer($cached);
            } catch (QuicException) {
                $response = null;
            }

            if ($response !== null && self::isOcspResponseFresh($response, $timestamp)) {
                return ['responseDer' => $cached, 'pendingCache' => null];
            }
        }

        $data = $this->fetchOcspData($uri, $requestDer);

        if ($data === null || $data === '') {
            return ['responseDer' => null, 'pendingCache' => null];
        }

        try {
            $response = OcspResponse::fromDer($data);
        } catch (QuicException) {
            return ['responseDer' => $data, 'pendingCache' => null];
        }

        $ttl = self::ocspCacheTtl($response);

        return [
            'responseDer' => $data,
            'pendingCache' => $ttl > 0 ? ['key' => $cacheKey, 'value' => $data, 'ttl' => $ttl] : null,
        ];
    }

    private function fetchOcspData(string $uri, string $requestDer): ?string
    {
        if ($this->revocationFetcher === null || !$this->isUrlAllowedForFetch($uri)) {
            return null;
        }

        if ($this->revocationFetcher instanceof RevocationTransport) {
            if (!$this->acquireFetchAttempt()) {
                return null;
            }

            try {
                $result = $this->revocationFetcher->fetchOcsp($uri, $requestDer);
            } catch (\Throwable) {
                return null;
            }
        } else {
            $result = $this->fetchUrl(self::appendOcspRequest($uri, $requestDer));
        }

        if (!\is_string($result) || $result === '' || \strlen($result) > self::MAX_FETCH_RESPONSE_BYTES) {
            return null;
        }

        return $result;
    }

    /**
     * @return list<CertificateData>
     */
    private function fetchAiaIssuers(CertificateData $certificate): array
    {
        if ($this->revocationFetcher === null && $this->revocationCache === null) {
            return [];
        }

        if (isset($this->aiaAttemptedCertificates[$certificate->id])) {
            return [];
        }

        $this->aiaAttemptedCertificates[$certificate->id] = true;
        $uris = $certificate->caIssuersUris();

        if ($uris === []) {
            return [];
        }

        $issuers = [];

        foreach ($uris as $uri) {
            if (!$this->isUrlAllowedForFetch($uri)) {
                continue;
            }

            $cacheKey = 'aia:' . $uri;
            $data = $this->cachedGet($cacheKey);
            $certificates = [];

            if ($data !== null) {
                $certificates = self::parseCertificatesFromData($data);

                if ($certificates === []) {
                    $data = null;
                }
            }

            if ($data === null) {
                if ($this->revocationFetcher === null || isset($this->aiaFetchedUrls[$uri])) {
                    continue;
                }

                if ($this->aiaFetchAttempts >= self::MAX_AIA_FETCHES) {
                    break;
                }

                $this->aiaFetchedUrls[$uri] = true;
                $this->aiaFetchAttempts++;
                $fetched = $this->fetchUrl($uri);

                if ($fetched === null) {
                    continue;
                }

                $certificates = self::parseCertificatesFromData($fetched);

                if ($certificates === []) {
                    continue;
                }

                $this->cachePut($cacheKey, $fetched, self::DEFAULT_AIA_CACHE_TTL);
            }

            foreach ($certificates as $candidate) {
                $issuers[] = $candidate;
            }
        }

        return $issuers;
    }

    private static function resolveCrlSigner(CertificateRevocationList $crl, CertificateData $issuer): ?CertificateData
    {
        if (X500Name::hasRdns($crl->issuerDer) && !X500Name::equals($crl->issuerDer, $issuer->subjectDer)) {
            return null;
        }

        if (!self::issuerKeyUsageAllowsCrlSigning($issuer)) {
            return null;
        }

        try {
            $publicKey = $issuer->publicKey();
        } catch (QuicException) {
            return null;
        }

        if (!self::verifySignature($crl->tbsRaw, $crl->signature, $publicKey, $crl->signatureAlgorithmOidHex)) {
            return null;
        }

        return $issuer;
    }

    private static function crlIssuerMatchesIssuer(CertificateRevocationList $crl, CertificateData $issuer): bool
    {
        return X500Name::hasRdns($crl->issuerDer) && X500Name::equals($crl->issuerDer, $issuer->subjectDer);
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

            if ($digest === null) {
                throw new QuicException('Unsupported OCSP CertID hash algorithm');
            } else {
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

        if ($issuer === null) {
            throw new QuicException('OCSP response has no issuing certificate');
        }

        try {
            $publicKey = $issuer->publicKey();

            if (
                self::verifySignature($response->tbsRaw, $response->signature, $publicKey, $response->signatureAlgorithmOidHex)
                && self::responderIdMatches($response, $issuer, true)
            ) {
                return;
            }
        } catch (QuicException $error) {
            \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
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

            if (!self::certificateKeyUsageAllowsDigitalSignature($candidate)) {
                $sawMissingEku = true;
                continue;
            }

            try {
                self::assertValidTime($candidate, $now);
            } catch (QuicException) {
                $sawExpiredCertificate = true;
                continue;
            }

            if (self::findVerifiedIssuer($candidate, [$issuer]) === null) {
                $sawWrongIssuer = true;
                continue;
            }

            try {
                NameConstraints::assertSatisfied($issuer, $candidate);
            } catch (QuicException) {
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

    private static function certificateKeyUsageAllowsDigitalSignature(CertificateData $certificate): bool
    {
        $extensions = $certificate->parsed['extensions'] ?? [];

        if (!\is_array($extensions) || !isset($extensions['keyUsage']) || !\is_string($extensions['keyUsage'])) {
            return true;
        }

        return \stripos($extensions['keyUsage'], 'Digital Signature') !== false;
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

    private static function appendOcspRequest(string $uri, string $requestDer): string
    {
        $encoded = \rawurlencode(\base64_encode($requestDer));

        return \rtrim($uri, '/') . '/' . $encoded;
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

    /**
     * @return list<CertificateData>
     */
    private static function parseCertificatesFromData(string $data): array
    {
        $certificates = [];

        if (\preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $data, $certificateMatches) > 0) {
            foreach ($certificateMatches[0] as $pem) {
                try {
                    $certificates[] = CertificateData::fromPem($pem);
                } catch (QuicException) {
                    // Malformed certificate in bundle is skipped while parsing the rest.
                }
            }

            if ($certificates !== []) {
                return $certificates;
            }
        }

        if (\preg_match('/-----BEGIN (?:PKCS7|CMS)-----.*?-----END (?:PKCS7|CMS)-----/s', $data, $bundleMatches) === 1) {
            $pkcs7Pem = $bundleMatches[0];
        } elseif (\str_starts_with($data, "\x30")) {
            try {
                return [CertificateData::fromDer($data)];
            } catch (QuicException) {
                // Input is not a single DER certificate; try PKCS#7/CMS parsing.
            }

            $pkcs7Pem = "-----BEGIN PKCS7-----\n"
                . \chunk_split(\base64_encode($data), 64, "\n")
                . "-----END PKCS7-----\n";
        } else {
            return [];
        }

        $pems = [];

        // Invalid key/certificate material is expected input; failure is reported via false.
        if (@\openssl_pkcs7_read($pkcs7Pem, $pems)) {
            foreach ($pems as $pem) {
                if (!\is_string($pem)) {
                    continue;
                }

                try {
                    $certificates[] = CertificateData::fromPem($pem);
                } catch (QuicException) {
                    // Malformed certificate in bundle is skipped while parsing the rest.
                }
            }
        }

        return $certificates;
    }

    /**
     * @param list<CertificateRevocationList> $crls
     */
    private static function crlCacheTtl(array $crls): int
    {
        $now = \time();
        $ttl = null;

        foreach ($crls as $crl) {
            if ($crl->nextUpdate === null) {
                continue;
            }

            $remaining = $crl->nextUpdate - $now;

            if ($remaining <= 0) {
                return 0;
            }

            $ttl = $ttl === null ? $remaining : \min($ttl, $remaining);
        }

        if ($ttl === null) {
            return self::DEFAULT_REVOCATION_CACHE_TTL;
        }

        return \max(1, \min($ttl, self::MAX_REVOCATION_CACHE_TTL));
    }

    private static function ocspCacheTtl(OcspResponse $response): int
    {
        if ($response->nextUpdate === null) {
            return self::DEFAULT_REVOCATION_CACHE_TTL;
        }

        $remaining = $response->nextUpdate - \time();

        if ($remaining <= 0) {
            return 0;
        }

        return \max(1, \min($remaining, self::MAX_REVOCATION_CACHE_TTL));
    }

    /**
     * @param list<CertificateRevocationList> $crls
     */
    private static function isCrlCollectionFresh(array $crls, int $now): bool
    {
        if ($crls === []) {
            return false;
        }

        foreach ($crls as $crl) {
            if ($crl->thisUpdate === null || $crl->thisUpdate > $now) {
                return false;
            }

            if ($crl->nextUpdate !== null && $crl->nextUpdate < $now) {
                return false;
            }
        }

        return true;
    }

    private static function isOcspResponseFresh(OcspResponse $response, int $now): bool
    {
        if ($response->producedAt === null || $response->thisUpdate === null) {
            return false;
        }

        if ($response->producedAt > $now || $response->thisUpdate > $now) {
            return false;
        }

        return $response->nextUpdate === null || $response->nextUpdate >= $now;
    }

    private function cachedGet(string $key): ?string
    {
        if ($this->revocationCache === null) {
            return null;
        }

        try {
            $value = $this->revocationCache->get($key);
        } catch (\Throwable) {
            return null;
        }

        return \is_string($value) && $value !== '' ? $value : null;
    }

    private function cachePut(string $key, string $value, int $ttl): void
    {
        if ($this->revocationCache === null || $ttl <= 0) {
            return;
        }

        try {
            $this->revocationCache->put($key, $value, $ttl);
        } catch (\Throwable) {
            // Revocation cache write is best-effort; validation must not depend on it.
        }
    }

    private function fetchUrl(string $url): ?string
    {
        if (\array_key_exists($url, $this->fetchedData)) {
            return $this->fetchedData[$url];
        }

        if ($this->revocationFetcher === null || !$this->isUrlAllowedForFetch($url)) {
            return null;
        }

        if (!$this->acquireFetchAttempt()) {
            return null;
        }

        try {
            if ($this->revocationFetcher instanceof RevocationTransport) {
                $result = $this->revocationFetcher->fetch($url);
            } else {
                $result = ($this->revocationFetcher)($url);
            }
        } catch (\Throwable) {
            $result = null;
        }

        if (!\is_string($result) || $result === '' || \strlen($result) > self::MAX_FETCH_RESPONSE_BYTES) {
            $this->fetchedData[$url] = null;

            return null;
        }

        $this->fetchedData[$url] = $result;

        return $result;
    }

    private function isUrlAllowedForFetch(string $url): bool
    {
        if ($this->allowInsecureRevocationUrls) {
            return FetchUrlPolicy::validateSyntax($url, true, true) !== null;
        }

        return FetchUrlPolicy::validateNetworkTarget($url, false, false) !== null;
    }

    private function acquireFetchAttempt(): bool
    {
        if ($this->totalFetchAttempts >= self::MAX_TOTAL_FETCH_ATTEMPTS) {
            return false;
        }

        $this->totalFetchAttempts++;

        return true;
    }

    private function resetFetchCache(): void
    {
        $this->fetchedData = [];
        $this->aiaFetchedUrls = [];
        $this->aiaAttemptedCertificates = [];
        $this->aiaFetchAttempts = 0;
        $this->totalFetchAttempts = 0;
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

        // Invalid key/certificate material is expected input; failure is reported via false.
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

    private function isTrusted(CertificateData $entry): bool
    {
        return isset($this->trustedIds[$entry->id]);
    }

    /**
     * @param list<CertificateData> ...$candidateLists
     */
    private static function findVerifiedIssuer(CertificateData $certificate, array ...$candidateLists): ?CertificateData
    {
        $issuerName = $certificate->parsed['issuer'] ?? null;

        if (!\is_array($issuerName)) {
            return null;
        }

        foreach ($candidateLists as $candidates) {
            foreach ($candidates as $candidate) {
                if ($candidate->id === $certificate->id) {
                    continue;
                }

                if ($candidate->subjectDer !== $certificate->issuerDer) {
                    $subject = $candidate->parsed['subject'] ?? null;

                    if (!\is_array($subject) || $subject != $issuerName) {
                        continue;
                    }
                }

                $cacheKey = $certificate->id . ':' . $candidate->id;

                if (isset(self::$issuerSignatureCache[$cacheKey])) {
                    if (self::$issuerSignatureCache[$cacheKey]) {
                        return $candidate;
                    }

                    continue;
                }

                try {
                    $publicKey = $candidate->publicKey();
                } catch (QuicException) {
                    continue;
                }

                // Invalid key/certificate material is expected input; failure is reported via false.
                $verified = @\openssl_x509_verify($certificate->cert, $publicKey) === 1;

                if (\count(self::$issuerSignatureCache) >= 256) {
                    self::$issuerSignatureCache = [];
                }

                self::$issuerSignatureCache[$cacheKey] = $verified;

                if ($verified) {
                    return $candidate;
                }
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

    private function matchesHostname(CertificateData $certificate, string $hostname): bool
    {
        $names = [];
        $ips = [];

        foreach ($certificate->subjectAltGeneralNames() as $generalName) {
            if ($generalName['tag'] === 0x82) {
                $name = \strtolower(\rtrim(\trim($generalName['value']), '.'));

                if ($name !== '') {
                    $names[] = $name;
                }
            } elseif ($generalName['tag'] === 0x87) {
                $packed = $generalName['value'];
                $length = \strlen($packed);

                if ($length !== 4 && $length !== 16) {
                    throw new QuicException('Invalid IP address in subjectAltName');
                }

                $ips[] = $packed;
            }
        }

        $isIp = \filter_var($hostname, \FILTER_VALIDATE_IP) !== false;

        if ($isIp) {
            $packedHost = \inet_pton($hostname);

            foreach ($ips as $packedIp) {
                if ($packedHost !== false && $packedHost === $packedIp) {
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

        if ($ips !== [] || !$this->allowCommonNameFallback) {
            return false;
        }

        $subject = $certificate->parsed['subject'] ?? [];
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
