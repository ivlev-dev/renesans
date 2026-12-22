<?php

declare(strict_types=1);

namespace Renesans\Mailer\Dkim;

use OpenSSLAsymmetricKey;
use Renesans\Mailer\Exception\DkimException;

final readonly class DkimOptions
{
    /**
     * @var list<string>
     */
    public const DEFAULT_HEADERS = [
        'From',
        'To',
        'Subject',
        'Date',
        'Message-ID',
        'MIME-Version',
        'Content-Type',
    ];

    public string $domain;

    public string $selector;

    public string $privateKey;

    /**
     * @var list<string>
     */
    public array $headers;

    public DkimCanonicalization $headerCanonicalization;

    public DkimCanonicalization $bodyCanonicalization;

    public int|false $bodyLength;

    public ?int $timestamp;

    public ?int $expiration;

    /**
     * @param string|OpenSSLAsymmetricKey $privateKey
     * @param list<string> $headers
     */
    public function __construct(
        string $domain,
        string $selector,
        string|OpenSSLAsymmetricKey $privateKey,
        array $headers = self::DEFAULT_HEADERS,
        DkimCanonicalization $headerCanonicalization = DkimCanonicalization::Relaxed,
        DkimCanonicalization $bodyCanonicalization = DkimCanonicalization::Relaxed,
        int|false $bodyLength = false,
        ?int $timestamp = null,
        ?int $expiration = null,
    ) {
        $domain = trim($domain);
        $selector = trim($selector);

        if ($domain === '' || preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.\-]*[A-Za-z0-9])?$/D', $domain) !== 1) {
            throw new DkimException('Invalid DKIM domain');
        }

        if ($selector === '' || preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9._\-]*[A-Za-z0-9])?$/D', $selector) !== 1) {
            throw new DkimException('Invalid DKIM selector');
        }

        if ($headers === []) {
            throw new DkimException('DKIM header list must not be empty');
        }

        $normalizedHeaders = [];

        foreach ($headers as $header) {
            if (preg_match('/^[A-Za-z0-9!#$%&\'*+\-.^_`|~]+$/D', $header) !== 1) {
                throw new DkimException('Invalid DKIM header name');
            }

            $normalizedHeaders[] = $header;
        }

        if ($bodyLength !== false && $bodyLength < 0) {
            throw new DkimException('DKIM body length must not be negative');
        }

        if ($timestamp !== null && $timestamp <= 0) {
            throw new DkimException('DKIM timestamp must be positive');
        }

        if ($expiration !== null && $expiration <= 0) {
            throw new DkimException('DKIM expiration must be positive');
        }

        if ($timestamp !== null && $expiration !== null && $expiration <= $timestamp) {
            throw new DkimException('DKIM expiration must be greater than timestamp');
        }

        $this->domain = $domain;
        $this->selector = $selector;
        $this->privateKey = self::normalizePrivateKey($privateKey);
        $this->headers = $normalizedHeaders;
        $this->headerCanonicalization = $headerCanonicalization;
        $this->bodyCanonicalization = $bodyCanonicalization;
        $this->bodyLength = $bodyLength;
        $this->timestamp = $timestamp;
        $this->expiration = $expiration;
    }

    /**
     * @param string|OpenSSLAsymmetricKey $privateKey
     */
    private static function normalizePrivateKey(string|OpenSSLAsymmetricKey $privateKey): string
    {
        if ($privateKey instanceof OpenSSLAsymmetricKey) {
            $details = openssl_pkey_get_details($privateKey);

            if ($details === false || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
                throw new DkimException('DKIM private key must be an RSA key');
            }

            $pem = '';

            if (!openssl_pkey_export($privateKey, $pem)) {
                throw new DkimException('Unable to export DKIM private key');
            }

            return $pem;
        }

        if (!str_contains($privateKey, '-----BEGIN') && is_file($privateKey) && is_readable($privateKey)) {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $contents = @file_get_contents($privateKey);

            if ($contents === false) {
                throw new DkimException('Unable to read DKIM private key file');
            }

            $privateKey = $contents;
        }

        // Invalid key/certificate material is expected input; failure is reported via false.
        $key = @openssl_pkey_get_private($privateKey);

        if ($key === false) {
            throw new DkimException('Invalid DKIM private key');
        }

        $details = openssl_pkey_get_details($key);

        if ($details === false || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            throw new DkimException('DKIM private key must be an RSA key');
        }

        $pem = '';

        if (!openssl_pkey_export($key, $pem)) {
            throw new DkimException('Unable to export DKIM private key');
        }

        return $pem;
    }
}
