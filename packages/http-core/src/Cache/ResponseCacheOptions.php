<?php

declare(strict_types=1);

namespace Renesans\Http\Cache;

use InvalidArgumentException;

final class ResponseCacheOptions
{
    public const array DEFAULT_STATUSES = [200, 203, 204, 300, 301, 404, 410];

    public const array DEFAULT_METHODS = ['GET', 'HEAD'];

    public readonly int|float $defaultTtl;

    public readonly int|float $ttl;

    /**
     * @var list<int>
     */
    public readonly array $cacheableStatuses;

    /**
     * @var list<string>
     */
    public readonly array $cacheableMethods;

    public readonly bool $addXCacheHeader;

    public readonly ?bool $xCacheHeader;

    public readonly string $xCacheHeaderName;

    /**
     * @param array<array-key, mixed> $cacheableStatuses
     * @param array<array-key, mixed> $cacheableMethods
     */
    public function __construct(
        int|float $defaultTtl = 60,
        array $cacheableStatuses = self::DEFAULT_STATUSES,
        array $cacheableMethods = self::DEFAULT_METHODS,
        public readonly int $maxEntries = 1000,
        public readonly int $maxBodyBytes = 1048576,
        public readonly bool $respectCacheControl = true,
        public readonly bool $bypassWithAuthorization = true,
        public readonly bool $bypassWithCookie = true,
        bool $addXCacheHeader = true,
        string $xCacheHeaderName = 'X-Cache',
        int|float|null $ttl = null,
        ?bool $xCacheHeader = null,
        public readonly bool $requireExplicitCacheability = true,
    ) {
        $effectiveTtl = $ttl ?? $defaultTtl;

        if (!\is_finite((float) $effectiveTtl) || $effectiveTtl < 0) {
            throw new InvalidArgumentException('Response cache TTL must be a finite non-negative number');
        }

        if (!\is_finite((float) $defaultTtl) || $defaultTtl < 0) {
            throw new InvalidArgumentException('Response cache default TTL must be a finite non-negative number');
        }

        if ($this->maxEntries < 0) {
            throw new InvalidArgumentException('Response cache max entries must not be negative');
        }

        if ($this->maxBodyBytes < 0) {
            throw new InvalidArgumentException('Response cache max body bytes must not be negative');
        }

        if ($cacheableStatuses === []) {
            throw new InvalidArgumentException('At least one cacheable status must be configured');
        }

        $statuses = [];

        foreach ($cacheableStatuses as $status) {
            if (!\is_int($status) || $status < 100 || $status > 599) {
                throw new InvalidArgumentException('Cacheable status must be between 100 and 599');
            }

            $statuses[$status] = true;
        }

        $this->cacheableStatuses = \array_keys($statuses);

        if ($cacheableMethods === []) {
            throw new InvalidArgumentException('At least one cacheable method must be configured');
        }

        $methods = [];

        foreach ($cacheableMethods as $method) {
            if (!\is_string($method) || \trim($method) === '') {
                throw new InvalidArgumentException('Cacheable method must be a non-empty string');
            }

            $methods[\strtoupper(\trim($method))] = true;
        }

        $this->cacheableMethods = \array_keys($methods);
        $this->defaultTtl = $defaultTtl;
        $this->ttl = $effectiveTtl;
        $xCacheName = \trim($xCacheHeaderName);
        $effectiveXCache = $xCacheHeader ?? $addXCacheHeader;

        if ($effectiveXCache) {
            if ($xCacheName === '' || \preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/D', $xCacheName) !== 1) {
                throw new InvalidArgumentException('Invalid X-Cache header name');
            }
        }

        $this->addXCacheHeader = $effectiveXCache;
        $this->xCacheHeader = $xCacheHeader;
        $this->xCacheHeaderName = $xCacheName !== '' ? $xCacheName : 'X-Cache';
    }
}
