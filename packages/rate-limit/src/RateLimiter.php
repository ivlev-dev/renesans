<?php

declare(strict_types=1);

namespace Renesans\RateLimit;

use Closure;

final class RateLimiter
{
    private readonly ?Closure $clock;

    public function __construct(
        private readonly RateLimitStoreInterface $store,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock;
    }

    public function attempt(
        string $key,
        int $maxAttempts,
        int $decaySeconds,
        RateLimitAlgorithm $algorithm = RateLimitAlgorithm::FixedWindow,
        int $cost = 1,
    ): RateLimitResult {
        $rule = new RateLimitRule($key, $maxAttempts, $decaySeconds, $algorithm, $cost);

        return $this->store->attempt($rule, $rule->key, $this->now());
    }

    public function attemptRule(RateLimitRule $rule, string $key): RateLimitResult
    {
        return $this->store->attempt($rule, $rule->bucketKey($key), $this->now());
    }

    public function check(
        string $key,
        int $maxAttempts,
        int $decaySeconds,
        RateLimitAlgorithm $algorithm = RateLimitAlgorithm::FixedWindow,
        int $cost = 1,
    ): RateLimitResult {
        $rule = new RateLimitRule($key, $maxAttempts, $decaySeconds, $algorithm, $cost);

        return $this->store->peek($rule, $rule->key, $this->now());
    }

    public function peek(
        string $key,
        int $maxAttempts,
        int $decaySeconds,
        RateLimitAlgorithm $algorithm = RateLimitAlgorithm::FixedWindow,
        int $cost = 1,
    ): RateLimitResult {
        return $this->check($key, $maxAttempts, $decaySeconds, $algorithm, $cost);
    }

    public function checkRule(RateLimitRule $rule, string $key): RateLimitResult
    {
        return $this->store->peek($rule, $rule->bucketKey($key), $this->now());
    }

    public function remaining(
        string $key,
        int $maxAttempts,
        int $decaySeconds,
        RateLimitAlgorithm $algorithm = RateLimitAlgorithm::FixedWindow,
        int $cost = 1,
    ): int {
        return $this->check($key, $maxAttempts, $decaySeconds, $algorithm, $cost)->remaining;
    }

    public function clear(string $key): void
    {
        if ($key === '' || ($key[0] <= ' ' && \trim($key) === '')) {
            throw new InvalidRateLimitException('Rate limit key must not be empty');
        }

        $this->store->clear($key);
    }

    public function reset(string $key): void
    {
        $this->clear($key);
    }

    public function getStore(): RateLimitStoreInterface
    {
        return $this->store;
    }

    private function now(): ?int
    {
        if ($this->clock === null) {
            return null;
        }

        $value = ($this->clock)();

        if (!\is_int($value)) {
            throw new InvalidRateLimitException('Rate limit clock must return an integer timestamp');
        }

        if ($value < 0) {
            throw new InvalidRateLimitException('Rate limit timestamp must not be negative');
        }

        return $value;
    }
}
