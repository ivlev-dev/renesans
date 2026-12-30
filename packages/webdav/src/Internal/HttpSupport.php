<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\WebDav\DavException;
use Renesans\WebDav\DavResource;
use Renesans\WebDav\Exceptions\BadRequestException;
use Renesans\WebDav\Lock;
use Renesans\WebDav\PathNormalizer;

final class HttpSupport
{
    private static ?DateTimeZone $utc = null;

    /**
     * @var array<int, string>
     */
    private static array $dateCache = [];

    public static function parseDepth(ServerRequestInterface $request, int $default, bool $allowOne): int
    {
        if (!$request->hasHeader('Depth')) {
            return $default;
        }

        $header = \trim($request->getHeaderLine('Depth'));

        if ($header === '') {
            return $default;
        }

        if ($header === '0') {
            return Lock::DEPTH_ZERO;
        }

        if ($header === '1' && $allowOne) {
            return 1;
        }

        if ($header === 'infinity' || \strtolower($header) === 'infinity') {
            return Lock::DEPTH_INFINITY;
        }

        if ($allowOne && $header === '1') {
            return 1;
        }

        throw new BadRequestException('Invalid Depth header');
    }

    public static function parseOverwrite(ServerRequestInterface $request): bool
    {
        if (!$request->hasHeader('Overwrite')) {
            return true;
        }

        $header = \strtoupper(\trim($request->getHeaderLine('Overwrite')));

        if ($header === '' || $header === 'T') {
            return true;
        }

        if ($header === 'F') {
            return false;
        }

        throw new BadRequestException('Invalid Overwrite header');
    }

    public static function parseTimeout(ServerRequestInterface $request, int $maxTimeout): ?int
    {
        if (!$request->hasHeader('Timeout')) {
            return null;
        }

        $header = $request->getHeaderLine('Timeout');

        if ($header === '') {
            return null;
        }

        if (\preg_match_all('/(Second-(\d+))|(Infinite)/i', $header, $matches) > 0) {
            foreach ($matches[0] as $index => $match) {
                if (\strcasecmp($match, 'Infinite') === 0) {
                    return $maxTimeout;
                }

                if (isset($matches[2][$index]) && $matches[2][$index] !== '') {
                    return (int) $matches[2][$index];
                }
            }
        }

        return null;
    }

    public static function parseDestination(ServerRequestInterface $request, string $basePath): string
    {
        $destination = \trim($request->getHeaderLine('Destination'));

        if ($destination === '') {
            throw new BadRequestException('Destination header is required');
        }

        if (
            $destination[0] === '/'
            && ($destination[1] ?? '') !== '/'
            && \strpbrk($destination, '?#') === false
        ) {
            return PathNormalizer::fromUriPath($destination, $basePath);
        }

        $parts = \parse_url($destination);

        if ($parts === false) {
            throw new BadRequestException('Invalid Destination header');
        }

        if (isset($parts['scheme']) || isset($parts['host'])) {
            $destinationScheme = \strtolower((string) ($parts['scheme'] ?? ''));
            $requestScheme = \strtolower($request->getUri()->getScheme());
            $destinationHost = \strtolower(\trim((string) ($parts['host'] ?? ''), '[]'));
            $requestHost = \strtolower(\trim($request->getUri()->getHost(), '[]'));
            $requestPort = $request->getUri()->getPort();

            if ($requestHost === '') {
                $hostHeader = \trim($request->getHeaderLine('Host'));

                if ($hostHeader === '') {
                    throw new DavException('Destination is on another server', 502);
                }

                $parsedHost = \parse_url('//' . $hostHeader);

                if ($parsedHost === false || !isset($parsedHost['host'])) {
                    throw new DavException('Destination is on another server', 502);
                }

                $requestHost = \strtolower(\trim($parsedHost['host'], '[]'));

                if ($requestPort === null && isset($parsedHost['port'])) {
                    $requestPort = $parsedHost['port'];
                }
            }

            if (
                ($destinationScheme !== 'http' && $destinationScheme !== 'https')
                || $destinationHost === ''
                || $requestHost === ''
                || $destinationHost !== $requestHost
                || ($requestScheme !== '' && $requestScheme !== $destinationScheme)
            ) {
                throw new DavException('Destination is on another server', 502);
            }

            $destinationPort = isset($parts['port']) ? (int) $parts['port'] : ($destinationScheme === 'https' ? 443 : 80);
            $effectiveRequestScheme = $requestScheme !== '' ? $requestScheme : $destinationScheme;
            $requestEffectivePort = $requestPort ?? ($effectiveRequestScheme === 'https' ? 443 : 80);

            if ($destinationPort !== (int) $requestEffectivePort) {
                throw new DavException('Destination is on another server', 502);
            }
        }

        $path = $parts['path'] ?? '';

        if ($path === '') {
            throw new BadRequestException('Invalid Destination header');
        }

        return PathNormalizer::fromUriPath($path, $basePath);
    }

    public static function hrefFor(string $path, string $basePath): string
    {
        if ($path === '/' || \strspn($path, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_.~/') === \strlen($path)) {
            $encoded = $path;
        } else {
            $encoded = '/' . \implode('/', \array_map(
                static fn (string $segment): string => \rawurlencode($segment),
                \explode('/', \ltrim($path, '/')),
            ));
        }

        if ($basePath === '' || $basePath === '/') {
            return $encoded;
        }

        $base = PathNormalizer::normalizeBasePath($basePath);

        if ($base === '') {
            return $encoded;
        }

        return $encoded === '/' ? $base : $base . $encoded;
    }

    public static function formatHttpDate(DateTimeImmutable $date): string
    {
        if ($date->getOffset() === 0) {
            $timestamp = $date->getTimestamp();

            if (isset(self::$dateCache[$timestamp])) {
                return self::$dateCache[$timestamp];
            }

            $formatted = $date->format('D, d M Y H:i:s \G\M\T');

            if (\count(self::$dateCache) < 512) {
                self::$dateCache[$timestamp] = $formatted;
            }

            return $formatted;
        }

        self::$utc ??= new DateTimeZone('UTC');

        return $date->setTimezone(self::$utc)->format('D, d M Y H:i:s \G\M\T');
    }

    public static function isNotModified(ServerRequestInterface $request, DavResource $resource): bool
    {
        if (!$request->hasHeader('If-None-Match') && !$request->hasHeader('If-Modified-Since')) {
            return false;
        }

        $ifNoneMatch = \trim($request->getHeaderLine('If-None-Match'));
        $etag = $resource->getQuotedEtag();

        if ($ifNoneMatch !== '' && $etag !== null) {
            if ($ifNoneMatch === '*') {
                return true;
            }

            foreach (\explode(',', $ifNoneMatch) as $candidate) {
                if (self::compareEtag(\trim($candidate), $etag)) {
                    return true;
                }
            }

            return false;
        }

        if (!$request->hasHeader('If-Modified-Since')) {
            return false;
        }

        $ifModifiedSince = \trim($request->getHeaderLine('If-Modified-Since'));

        if ($ifModifiedSince !== '' && $resource->lastModified !== null) {
            $timestamp = \strtotime($ifModifiedSince);

            if ($timestamp !== false && $resource->lastModified->getTimestamp() <= $timestamp) {
                return true;
            }
        }

        return false;
    }

    public static function relativePath(string $path, string $root): string
    {
        $path = PathNormalizer::normalize($path);
        $root = PathNormalizer::normalize($root);

        if ($path === $root) {
            return '';
        }

        if ($root === '/') {
            return \ltrim($path, '/');
        }

        if (\str_starts_with($path, $root . '/')) {
            return \substr($path, \strlen($root) + 1);
        }

        return \ltrim(\substr($path, \strlen($root)), '/');
    }

    public static function joinRelativePath(string $base, string $relative): string
    {
        if ($relative === '') {
            return PathNormalizer::normalize($base);
        }

        return PathNormalizer::normalize(\rtrim($base, '/') . '/' . $relative);
    }

    private static function compareEtag(string $left, string $right): bool
    {
        if (\str_starts_with($left, 'W/')) {
            $left = \substr($left, 2);
        }

        if (\str_starts_with($right, 'W/')) {
            $right = \substr($right, 2);
        }

        return \trim($left) === \trim($right);
    }
}
