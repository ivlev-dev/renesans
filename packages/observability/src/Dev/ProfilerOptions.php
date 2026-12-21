<?php

declare(strict_types=1);

namespace Renesans\Observability\Dev;

use InvalidArgumentException;

/**
 * Runtime options for profiler middleware and endpoint.
 *
 * The profiler is active only when both enabled and debug are true, so a
 * production configuration (app.debug = false) remains a complete no-op.
 */
final readonly class ProfilerOptions
{
    /**
     * @var list<string>
     */
    public array $middleware;

    /**
     * @param array<array-key, mixed> $config
     * @param array<array-key, mixed> $middleware
     */
    public function __construct(
        public bool $enabled = true,
        public bool $debug = false,
        public bool $toolbar = true,
        public int $maxEntries = 50,
        public float $ttlSeconds = 300.0,
        public int $maxSectionEntries = 100,
        public int $maxToolbarBodyBytes = 2_000_000,
        public array $config = [],
        array $middleware = [],
        public ?string $cspNonce = null,
    ) {
        if ($this->maxEntries < 1) {
            throw new InvalidArgumentException('Profiler maxEntries must be at least 1');
        }

        if (!is_finite($this->ttlSeconds) || $this->ttlSeconds <= 0.0) {
            throw new InvalidArgumentException('Profiler ttlSeconds must be a finite positive number');
        }

        if ($this->maxSectionEntries < 1) {
            throw new InvalidArgumentException('Profiler maxSectionEntries must be at least 1');
        }

        if ($this->maxToolbarBodyBytes < 0) {
            throw new InvalidArgumentException('Profiler maxToolbarBodyBytes must not be negative');
        }

        if ($this->cspNonce !== null && trim($this->cspNonce) === '') {
            throw new InvalidArgumentException('Profiler CSP nonce must not be empty');
        }

        $items = [];

        foreach ($middleware as $item) {
            if (!is_string($item) || trim($item) === '') {
                throw new InvalidArgumentException('Profiler middleware names must be non-empty strings');
            }

            $items[] = trim($item);
        }

        $this->middleware = $items;
    }

    public function isActive(): bool
    {
        return $this->enabled && $this->debug;
    }
}
