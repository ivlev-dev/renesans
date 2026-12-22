<?php

declare(strict_types=1);

namespace Renesans\Filesystem\S3;

use Renesans\Filesystem\Exception\InvalidConfigurationException;
use Renesans\Filesystem\Exception\InvalidPathException;
use Renesans\Filesystem\PathNormalizer;

final class S3Options
{
    private readonly string $normalizedPrefixValue;

    public function __construct(
        public readonly string $bucket,
        public readonly string $accessKey,
        public readonly string $secretKey,
        public readonly string $region = 'us-east-1',
        public readonly ?string $endpoint = null,
        public readonly ?string $sessionToken = null,
        public readonly bool $pathStyle = true,
        public readonly string $prefix = '',
        public readonly ?string $publicBaseUrl = null,
        public readonly bool $useSsl = true,
        public readonly string $defaultAcl = '',
        public readonly bool $allowInsecureHttp = false,
    ) {
        if (trim($bucket) === '' || str_contains($bucket, '/')) {
            throw new InvalidConfigurationException('S3 bucket name is invalid');
        }

        if (trim($region) === '') {
            throw new InvalidConfigurationException('S3 region must not be empty');
        }

        if (trim($accessKey) === '' || trim($secretKey) === '') {
            throw new InvalidConfigurationException('S3 credentials must not be empty');
        }

        if ($endpoint !== null && trim($endpoint) === '') {
            throw new InvalidConfigurationException('S3 endpoint must not be empty');
        }

        if ($publicBaseUrl !== null && trim($publicBaseUrl) === '') {
            throw new InvalidConfigurationException('S3 public base URL must not be empty');
        }

        if ($endpoint !== null) {
            self::validateUrl($this->resolvedEndpoint(), $this->useSsl, $this->allowInsecureHttp, 'endpoint');
        }

        if ($publicBaseUrl !== null) {
            self::validateUrl(trim($publicBaseUrl), $this->useSsl, $this->allowInsecureHttp, 'public base URL');
        }

        $this->normalizedPrefixValue = $this->normalizePrefix();
    }

    public function normalizedPrefix(): string
    {
        return $this->normalizedPrefixValue;
    }

    private function normalizePrefix(): string
    {
        try {
            return PathNormalizer::normalize($this->prefix);
        } catch (InvalidPathException $exception) {
            throw new InvalidConfigurationException('Invalid S3 prefix: ' . $this->prefix, 0, $exception);
        }
    }

    private static function validateUrl(
        string $url,
        bool $useSsl,
        bool $allowInsecureHttp,
        string $label,
    ): void {
        if (str_contains($url, '://') || str_starts_with($url, '//')) {
            $candidate = $url;
        } else {
            $candidate = ($useSsl ? 'https' : 'http') . '://' . $url;
        }

        $parts = parse_url($candidate);

        if (!is_array($parts)) {
            throw new InvalidConfigurationException('Invalid S3 ' . $label . ': ' . $url);
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = $parts['host'] ?? null;

        if (($scheme !== 'http' && $scheme !== 'https') || !is_string($host) || $host === '') {
            throw new InvalidConfigurationException('S3 ' . $label . ' must use http or https with a host');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidConfigurationException('S3 ' . $label . ' must not contain credentials');
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidConfigurationException('S3 ' . $label . ' must not contain a query string or fragment');
        }

        if ($scheme === 'http' && !$allowInsecureHttp && $useSsl) {
            throw new InvalidConfigurationException(
                'S3 ' . $label . ' must use HTTPS; set allowInsecureHttp=true explicitly for localhost/development',
            );
        }
    }

    public function resolvedEndpoint(): string
    {
        $endpoint = $this->endpoint;
        if ($endpoint === null) {
            $scheme = $this->useSsl ? 'https' : 'http';

            return $scheme . '://s3.' . $this->region . '.amazonaws.com';
        }

        if (str_contains($endpoint, '://')) {
            return $endpoint;
        }

        $scheme = $this->useSsl ? 'https' : 'http';

        return $scheme . '://' . $endpoint;
    }
}
