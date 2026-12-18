<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Device;

use Closure;
use InvalidArgumentException;

final class InMemoryDeviceUserCodeRateLimiter implements DeviceUserCodeRateLimiterInterface
{
    /**
     * @var array<string, list<int>>
     */
    private array $failures = [];

    public function __construct(
        private readonly int $maxAttempts = 10,
        private readonly int $windowSeconds = 900,
        private readonly ?Closure $clock = null,
    ) {
        if ($this->maxAttempts < 1) {
            throw new InvalidArgumentException('Max attempts must be positive');
        }

        if ($this->windowSeconds < 1) {
            throw new InvalidArgumentException('Rate limit window must be positive');
        }
    }

    public function allow(string $key): bool
    {
        $attempts = $this->recentFailures($key);

        return count($attempts) < $this->maxAttempts;
    }

    public function recordFailure(string $key): void
    {
        $attempts = $this->recentFailures($key);
        $attempts[] = $this->now();
        $this->failures[$key] = $attempts;
    }

    public function reset(string $key): void
    {
        unset($this->failures[$key]);
    }

    /**
     * @return list<int>
     */
    private function recentFailures(string $key): array
    {
        $cutoff = $this->now() - $this->windowSeconds;
        $existing = $this->failures[$key] ?? [];

        if ($existing === []) {
            return [];
        }

        $attempts = [];

        foreach ($existing as $timestamp) {
            if ($timestamp > $cutoff) {
                $attempts[] = $timestamp;
            }
        }

        if ($attempts === []) {
            unset($this->failures[$key]);
        } else {
            $this->failures[$key] = $attempts;
        }

        return $attempts;
    }

    private function now(): int
    {
        if ($this->clock === null) {
            return time();
        }

        return ($this->clock)();
    }
}
