<?php

declare(strict_types=1);

namespace Renesans\Filesystem;

use HashContext;
use InvalidArgumentException;
use Renesans\Filesystem\Exception\InvalidPathException;

final class UrlSigner
{
    private readonly HashContext $secretContext;

    private readonly ?HashContext $previousSecretContext;

    public function __construct(
        private readonly string $secret,
        private readonly ?string $previousSecret = null,
    ) {
        if ($secret === '') {
            throw new InvalidArgumentException('URL signer secret must not be empty');
        }

        if ($previousSecret === '') {
            throw new InvalidArgumentException('Previous URL signer secret must not be empty');
        }

        $this->secretContext = hash_init('sha256', HASH_HMAC, $secret);
        $this->previousSecretContext = $previousSecret === null ? null : hash_init('sha256', HASH_HMAC, $previousSecret);
    }

    /**
     * @param array<string, string> $extra
     */
    public function sign(string $path, int $expiresAt, string $method = 'GET', array $extra = []): string
    {
        $normalizedPath = PathNormalizer::normalizeFile($path);
        $normalizedMethod = $this->normalizeMethod($method);

        return $this->computeSignature($normalizedPath, $expiresAt, $normalizedMethod, $extra, $this->secretContext);
    }

    /**
     * @param array<string, string> $extra
     */
    public function verify(
        string $path,
        string $signature,
        int $expiresAt,
        ?int $now = null,
        string $method = 'GET',
        array $extra = [],
    ): bool {
        try {
            $normalizedPath = PathNormalizer::normalizeFile($path);
            $normalizedMethod = $this->normalizeMethod($method);
        } catch (InvalidPathException|InvalidArgumentException) {
            return false;
        }

        $currentTime = $now ?? time();
        if ($expiresAt < $currentTime) {
            return false;
        }

        if ($signature === '') {
            return false;
        }

        $expected = $this->computeSignature($normalizedPath, $expiresAt, $normalizedMethod, $extra, $this->secretContext);
        if (hash_equals($expected, $signature)) {
            return true;
        }

        if ($this->previousSecretContext !== null) {
            $previous = $this->computeSignature($normalizedPath, $expiresAt, $normalizedMethod, $extra, $this->previousSecretContext);
            if (hash_equals($previous, $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $extra
     */
    public function buildUrl(
        string $baseUrl,
        string $path,
        int $expiresAt,
        string $method = 'GET',
        array $extra = [],
    ): SignedUrl {
        $normalizedPath = PathNormalizer::normalizeFile($path);
        $normalizedMethod = $this->normalizeMethod($method);
        $signature = $this->computeSignature($normalizedPath, $expiresAt, $normalizedMethod, $extra, $this->secretContext);

        $query = $extra;
        $query['expires'] = (string) $expiresAt;
        $query['signature'] = $signature;
        if ($normalizedMethod !== 'GET') {
            $query['method'] = $normalizedMethod;
        }
        ksort($query, SORT_STRING);

        $base = rtrim($baseUrl, '/');
        $url = $base . '/' . PathNormalizer::encodePath($normalizedPath) . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return new SignedUrl($url, $expiresAt, $signature, $normalizedMethod, $extra);
    }

    /**
     * @param array<string, string> $extra
     */
    private function computeSignature(string $path, int $expiresAt, string $method, array $extra, HashContext $context): string
    {
        $canonicalExtra = '';
        if ($extra !== []) {
            ksort($extra, SORT_STRING);
            $canonicalExtra = http_build_query($extra, '', '&', PHP_QUERY_RFC3986);
        }
        $payload = $method . "\n" . $path . "\n" . $expiresAt . "\n" . $canonicalExtra;
        $copy = hash_copy($context);
        hash_update($copy, $payload);
        $mac = hash_final($copy, true);

        return rtrim(strtr(base64_encode($mac), '+/', '-_'), '=');
    }

    private function normalizeMethod(string $method): string
    {
        $normalized = strtoupper(trim($method));
        if ($normalized === '' || strspn($normalized, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ') !== strlen($normalized)) {
            throw new InvalidArgumentException('Invalid HTTP method: ' . $method);
        }

        return $normalized;
    }
}
