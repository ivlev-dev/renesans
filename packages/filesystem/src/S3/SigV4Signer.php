<?php

declare(strict_types=1);

namespace Renesans\Filesystem\S3;

use InvalidArgumentException;

final class SigV4Signer
{
    private const ALGORITHM = 'AWS4-HMAC-SHA256';

    private const UNSIGNED_PAYLOAD = 'UNSIGNED-PAYLOAD';

    private const URI_CACHE_LIMIT = 256;

    private const HEADER_NAME_CACHE_LIMIT = 256;

    /** @var array<string, string> */
    private static array $canonicalUriCache = [];

    /** @var array<string, string> */
    private static array $headerNameCache = [];

    /** @var array<string, string> */
    private array $signingKeys = [];

    public function __construct(
        private readonly string $accessKey,
        private readonly string $secretKey,
        private readonly string $region,
        private readonly ?string $sessionToken = null,
        private readonly string $service = 's3',
    ) {
        if ($this->accessKey === '' || $this->secretKey === '') {
            throw new InvalidArgumentException('AWS access key and secret key must not be empty');
        }

        if ($this->region === '') {
            throw new InvalidArgumentException('AWS region must not be empty');
        }

        if ($this->service === '') {
            throw new InvalidArgumentException('AWS service must not be empty');
        }
    }

    public static function uriEncode(string $value, bool $encodeSlash = true): string
    {
        $encoded = rawurlencode($value);

        return $encodeSlash ? $encoded : str_replace('%2F', '/', $encoded);
    }

    public static function canonicalUri(string $path): string
    {
        if ($path === '') {
            return '/';
        }

        $cached = self::$canonicalUriCache[$path] ?? null;
        if ($cached !== null) {
            return $cached;
        }

        if ($path[0] !== '/') {
            $path = '/' . $path;
        }

        $length = strlen($path);
        if (strspn($path, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_.~/') === $length) {
            $result = $path;
        } else {
            $result = str_replace('%2F', '/', rawurlencode($path));
        }

        if (count(self::$canonicalUriCache) >= self::URI_CACHE_LIMIT) {
            self::$canonicalUriCache = [];
        }
        self::$canonicalUriCache[$path] = $result;

        return $result;
    }

    /**
     * @param array<string, string> $query
     */
    public static function canonicalQuery(array $query): string
    {
        if ($query === []) {
            return '';
        }

        return self::buildCanonicalQuery(self::encodeQuery($query));
    }

    public static function signingKey(string $secretKey, string $dateStamp, string $region, string $service): string
    {
        $dateKey = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
        $regionKey = hash_hmac('sha256', $region, $dateKey, true);
        $serviceKey = hash_hmac('sha256', $service, $regionKey, true);

        return hash_hmac('sha256', 'aws4_request', $serviceKey, true);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public function signRequest(
        string $method,
        string $path,
        array $query,
        array $headers,
        string $payloadHash,
        int $timestamp,
    ): array {
        $method = strtoupper($method);
        $date = gmdate('Ymd\THis\Z', $timestamp);
        $headersToSend = $headers;
        $signingHeaders = $headers;

        $headersToSend['x-amz-date'] = $date;
        $signingHeaders['x-amz-date'] = $date;

        if ($this->sessionToken !== null && $this->sessionToken !== '') {
            $headersToSend['x-amz-security-token'] = $this->sessionToken;
            $signingHeaders['x-amz-security-token'] = $this->sessionToken;
        }

        if ($this->service === 's3' && !$this->hasHeader($signingHeaders, 'x-amz-content-sha256')) {
            $headersToSend['x-amz-content-sha256'] = $payloadHash;
            $signingHeaders['x-amz-content-sha256'] = $payloadHash;
        }

        if (!$this->hasHeader($headers, 'host')) {
            throw new InvalidArgumentException('Host header is required for AWS SigV4 signing');
        }

        $canonical = $this->buildCanonicalHeaders($signingHeaders);
        $canonicalRequest = $method . "\n"
            . self::canonicalUri($path) . "\n"
            . self::canonicalQuery($query) . "\n"
            . $canonical['canonicalHeaders'] . "\n"
            . $canonical['signedHeaders'] . "\n"
            . $payloadHash;

        $dateStamp = substr($date, 0, 8);
        $scope = $dateStamp . '/' . $this->region . '/' . $this->service . '/aws4_request';
        $stringToSign = self::ALGORITHM . "\n"
            . $date . "\n"
            . $scope . "\n"
            . hash('sha256', $canonicalRequest);

        $signature = hash_hmac('sha256', $stringToSign, $this->signingKeyFor($dateStamp), false);

        $headersToSend['Authorization'] = self::ALGORITHM
            . ' Credential=' . $this->accessKey . '/' . $scope
            . ', SignedHeaders=' . $canonical['signedHeaders']
            . ', Signature=' . $signature;

        return $headersToSend;
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    public function presign(
        string $method,
        string $path,
        array $query,
        array $headers,
        int $timestamp,
        int $expires,
    ): string {
        if ($expires < 1 || $expires > 604800) {
            throw new InvalidArgumentException('Presigned URL expiry must be between 1 and 604800 seconds');
        }

        if (!$this->hasHeader($headers, 'host')) {
            throw new InvalidArgumentException('Host header is required for AWS SigV4 presigning');
        }

        $method = strtoupper($method);
        $date = gmdate('Ymd\THis\Z', $timestamp);
        $dateStamp = substr($date, 0, 8);
        $scope = $dateStamp . '/' . $this->region . '/' . $this->service . '/aws4_request';
        $canonical = $this->buildCanonicalHeaders($headers);

        $params = $query;
        $params['X-Amz-Algorithm'] = self::ALGORITHM;
        $params['X-Amz-Credential'] = $this->accessKey . '/' . $scope;
        $params['X-Amz-Date'] = $date;
        $params['X-Amz-Expires'] = (string) $expires;
        $params['X-Amz-SignedHeaders'] = $canonical['signedHeaders'];

        if ($this->sessionToken !== null && $this->sessionToken !== '') {
            $params['X-Amz-Security-Token'] = $this->sessionToken;
        }

        $encoded = self::encodeQuery($params);
        $canonicalRequest = $method . "\n"
            . self::canonicalUri($path) . "\n"
            . self::buildCanonicalQuery($encoded) . "\n"
            . $canonical['canonicalHeaders'] . "\n"
            . $canonical['signedHeaders'] . "\n"
            . self::UNSIGNED_PAYLOAD;

        $stringToSign = self::ALGORITHM . "\n"
            . $date . "\n"
            . $scope . "\n"
            . hash('sha256', $canonicalRequest);

        $signature = hash_hmac('sha256', $stringToSign, $this->signingKeyFor($dateStamp), false);
        $signatureKey = 'X-Amz-Signature';
        if (array_key_exists($signatureKey, $encoded)) {
            $encoded[$signatureKey] = $signature;

            return self::buildCanonicalQuery($encoded);
        }

        $result = '';
        $inserted = false;

        foreach ($encoded as $key => $value) {
            $key = (string) $key;
            if (!$inserted && strcmp($signatureKey, $key) < 0) {
                $result .= ($result === '' ? '' : '&') . $signatureKey . '=' . $signature;
                $inserted = true;
            }
            $result .= ($result === '' ? '' : '&') . $key . '=' . $value;
        }

        if (!$inserted) {
            $result .= ($result === '' ? '' : '&') . $signatureKey . '=' . $signature;
        }

        return $result;
    }

    /**
     * @param array<string, string> $headers
     */
    private function hasHeader(array $headers, string $name): bool
    {
        foreach ($headers as $headerName => $_) {
            if (strtolower($headerName) === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $headers
     * @return array{canonicalHeaders: string, signedHeaders: string}
     */
    private function buildCanonicalHeaders(array $headers): array
    {
        $normalized = [];

        foreach ($headers as $name => $value) {
            $lower = self::$headerNameCache[$name] ?? null;
            if ($lower === null) {
                $lower = strtolower(trim($name));
                if (count(self::$headerNameCache) >= self::HEADER_NAME_CACHE_LIMIT) {
                    self::$headerNameCache = [];
                }
                self::$headerNameCache[$name] = $lower;
            }
            if ($lower === '') {
                throw new InvalidArgumentException('Header name must not be empty');
            }
            $trimmed = trim($value);
            $normalizedValue = strpbrk($trimmed, " \t\n\r\f\x0B") === false
                ? $trimmed
                : (preg_replace('/\s+/', ' ', $trimmed) ?? $trimmed);
            if (isset($normalized[$lower])) {
                $normalized[$lower] .= ',' . $normalizedValue;
                continue;
            }
            $normalized[$lower] = $normalizedValue;
        }

        ksort($normalized, SORT_STRING);

        $canonicalHeaders = '';
        $signedHeaders = '';

        foreach ($normalized as $name => $value) {
            $canonicalHeaders .= $name . ':' . $value . "\n";
            $signedHeaders .= ($signedHeaders === '' ? '' : ';') . $name;
        }

        return [
            'canonicalHeaders' => $canonicalHeaders,
            'signedHeaders' => $signedHeaders,
        ];
    }

    /**
     * @param array<string, string> $query
     * @return array<array-key, string>
     */
    private static function encodeQuery(array $query): array
    {
        $encoded = [];

        foreach ($query as $key => $value) {
            $encoded[rawurlencode((string) $key)] = rawurlencode((string) $value);
        }

        ksort($encoded, SORT_STRING);

        return $encoded;
    }

    /**
     * @param array<array-key, string> $encoded
     */
    private static function buildCanonicalQuery(array $encoded): string
    {
        $result = '';

        foreach ($encoded as $key => $value) {
            $result .= ($result === '' ? '' : '&') . $key . '=' . $value;
        }

        return $result;
    }

    private function signingKeyFor(string $dateStamp): string
    {
        $key = $this->signingKeys[$dateStamp] ?? null;
        if ($key !== null) {
            return $key;
        }

        $key = self::signingKey($this->secretKey, $dateStamp, $this->region, $this->service);
        if (count($this->signingKeys) >= 16) {
            $this->signingKeys = [];
        }
        $this->signingKeys[$dateStamp] = $key;

        return $key;
    }
}
