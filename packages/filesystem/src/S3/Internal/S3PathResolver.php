<?php

declare(strict_types=1);

namespace Renesans\Filesystem\S3\Internal;

use Renesans\Filesystem\Exception\InvalidConfigurationException;
use Renesans\Filesystem\Exception\InvalidPathException;
use Renesans\Filesystem\PathNormalizer;
use Renesans\Filesystem\S3\S3Options;
use Renesans\Filesystem\S3\SigV4Signer;

/**
 * Resolves S3 endpoint, host, key and path layout from configuration.
 *
 * @internal
 */
final class S3PathResolver
{
    private readonly string $scheme;

    private readonly string $hostHeader;

    private readonly string $basePath;

    private readonly string $bucketBasePath;

    private readonly string $prefix;

    private readonly string $prefixWithSlash;

    private readonly ?string $publicBaseUrl;

    public function __construct(private readonly S3Options $options)
    {
        $endpoint = $options->resolvedEndpoint();
        $parts = parse_url($endpoint);

        if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            throw new InvalidConfigurationException('Invalid S3 endpoint: ' . $endpoint);
        }

        $scheme = strtolower((string) $parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new InvalidConfigurationException('S3 endpoint scheme must be http or https');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidConfigurationException('S3 endpoint must not contain credentials');
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidConfigurationException('S3 endpoint must not contain a query string or fragment');
        }

        if ($scheme === 'http' && !$options->allowInsecureHttp && $options->useSsl) {
            throw new InvalidConfigurationException(
                'S3 endpoint must use HTTPS; set allowInsecureHttp=true explicitly for localhost/development',
            );
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $host = (string) $parts['host'];
        if (!$options->pathStyle) {
            $host = $options->bucket . '.' . $host;
        }

        $this->scheme = $scheme;
        $this->hostHeader = $host . ($port !== null && $port !== $defaultPort ? ':' . $port : '');

        $endpointPath = isset($parts['path']) ? trim((string) $parts['path'], '/') : '';
        $this->basePath = $endpointPath === '' ? '' : '/' . $endpointPath;
        $this->bucketBasePath = $options->pathStyle ? $this->basePath . '/' . $options->bucket : $this->basePath;
        $this->prefix = $options->normalizedPrefix();
        $this->prefixWithSlash = $this->prefix === '' ? '' : $this->prefix . '/';
        $this->publicBaseUrl = $options->publicBaseUrl === null ? null : rtrim($options->publicBaseUrl, '/');
    }

    public function scheme(): string
    {
        return $this->scheme;
    }

    public function hostHeader(): string
    {
        return $this->hostHeader;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function publicBaseUrl(): ?string
    {
        return $this->publicBaseUrl;
    }

    public function objectKey(string $normalizedPath): string
    {
        if ($this->prefix === '' || $normalizedPath === '') {
            return $normalizedPath;
        }

        return $this->prefixWithSlash . $normalizedPath;
    }

    public function rawPath(string $key): string
    {
        if ($this->options->pathStyle) {
            return $key === '' ? $this->bucketBasePath : $this->bucketBasePath . '/' . $key;
        }

        return $this->basePath . '/' . $key;
    }

    public function bucketRawPath(): string
    {
        return $this->rawPath('');
    }

    public function absoluteUrl(string $rawPath): string
    {
        return $this->scheme . '://' . $this->hostHeader . SigV4Signer::canonicalUri($rawPath);
    }

    public function publicUrlForKey(string $key): string
    {
        return $this->publicBaseUrl . '/' . PathNormalizer::encodePath($key);
    }

    public function storagePathFromKey(string $key): ?string
    {
        if ($this->prefixWithSlash !== '') {
            if (!str_starts_with($key, $this->prefixWithSlash)) {
                return null;
            }
            $key = substr($key, strlen($this->prefixWithSlash));
        }

        if ($key === '') {
            return '';
        }

        try {
            return PathNormalizer::normalize($key);
        } catch (InvalidPathException) {
            return null;
        }
    }
}
