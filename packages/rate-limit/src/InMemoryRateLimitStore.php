<?php

declare(strict_types=1);

namespace Renesans\RateLimit;

use Closure;

final class InMemoryRateLimitStore implements RateLimitStoreInterface
{
    /**
     * @var array<string, int>
     */
    private array $fixedUsed = [];

    /**
     * @var array<string, int>
     */
    private array $fixedWindow = [];

    /**
     * @var array<string, list<int>>
     */
    private array $sliding = [];

    /**
     * @var array<string, float>
     */
    private array $tokenTokens = [];

    /**
     * @var array<string, int>
     */
    private array $tokenTimestamps = [];

    private readonly ?Closure $clock;

    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock;
    }

    public function attempt(RateLimitRule $rule, string $key, ?int $now = null): RateLimitResult
    {
        return $this->handle($rule, $key, $this->resolveNow($now), true);
    }

    public function peek(RateLimitRule $rule, string $key, ?int $now = null): RateLimitResult
    {
        return $this->handle($rule, $key, $this->resolveNow($now), false);
    }

    public function clear(string $key): void
    {
        $this->assertKey($key);
        unset(
            $this->fixedUsed[$key],
            $this->fixedWindow[$key],
            $this->sliding[$key],
            $this->tokenTokens[$key],
            $this->tokenTimestamps[$key],
        );
    }

    private function handle(RateLimitRule $rule, string $key, int $now, bool $consume): RateLimitResult
    {
        $this->assertKey($key);

        return match ($rule->algorithm) {
            RateLimitAlgorithm::FixedWindow => $this->handleFixed($rule, $key, $now, $consume),
            RateLimitAlgorithm::SlidingWindow => $this->handleSliding($rule, $key, $now, $consume),
            RateLimitAlgorithm::TokenBucket => $this->handleTokenBucket($rule, $key, $now, $consume),
        };
    }

    private function handleFixed(RateLimitRule $rule, string $key, int $now, bool $consume): RateLimitResult
    {
        $windowStart = \intdiv($now, $rule->decaySeconds) * $rule->decaySeconds;
        $resetAt = $windowStart + $rule->decaySeconds;
        $storedWindow = $this->fixedWindow[$key] ?? null;
        $used = $storedWindow === $windowStart ? $this->fixedUsed[$key] : 0;
        $allowed = $used + $rule->cost <= $rule->maxAttempts;
        $resultUsed = $allowed && $consume ? $used + $rule->cost : $used;

        if ($consume) {
            if ($storedWindow !== null && $storedWindow !== $windowStart && !$allowed) {
                unset($this->fixedUsed[$key], $this->fixedWindow[$key]);
            } else {
                $this->fixedUsed[$key] = $resultUsed;
                $this->fixedWindow[$key] = $windowStart;
            }
        }

        $retryAfter = $allowed ? 0 : \max(1, $resetAt - $now);

        return new RateLimitResult(
            $allowed,
            $rule->maxAttempts,
            \max(0, $rule->maxAttempts - $resultUsed),
            $resetAt,
            $retryAfter,
            $resultUsed,
            $rule->algorithm,
            $key,
        );
    }

    private function handleSliding(RateLimitRule $rule, string $key, int $now, bool $consume): RateLimitResult
    {
        $cutoff = $now - $rule->decaySeconds;
        $stored = $this->sliding[$key] ?? null;
        $used = 0;
        $oldest = null;
        $allActive = false;

        if ($stored !== null) {
            $count = \count($stored);

            if ($count > 0 && $stored[0] > $cutoff) {
                $used = $count;
                $oldest = $stored[0];
                $allActive = true;
            } else {
                foreach ($stored as $timestamp) {
                    if ($timestamp > $cutoff) {
                        if ($oldest === null) {
                            $oldest = $timestamp;
                        }

                        $used++;
                    }
                }
            }
        }

        $allowed = $used + $rule->cost <= $rule->maxAttempts;
        $resultUsed = $used;

        if ($consume) {
            if ($allowed) {
                $resultUsed = $used + $rule->cost;

                if ($allActive) {
                    if ($now >= $stored[$used - 1]) {
                        for ($index = 0; $index < $rule->cost; $index++) {
                            $this->sliding[$key][] = $now;
                        }
                    } else {
                        $active = $stored;

                        for ($index = 0; $index < $rule->cost; $index++) {
                            $active[] = $now;
                        }

                        \sort($active);
                        $this->sliding[$key] = $active;
                        $oldest = $active[0];
                    }
                } else {
                    $active = [];

                    if ($stored !== null) {
                        foreach ($stored as $timestamp) {
                            if ($timestamp > $cutoff) {
                                $active[] = $timestamp;
                            }
                        }
                    }

                    for ($index = 0; $index < $rule->cost; $index++) {
                        $active[] = $now;
                    }

                    \sort($active);
                    $this->sliding[$key] = $active;
                    $oldest = $active[0];
                }
            } elseif ($used === 0) {
                unset($this->sliding[$key]);
            } elseif (!$allActive) {
                $active = [];

                foreach ($stored as $timestamp) {
                    if ($timestamp > $cutoff) {
                        $active[] = $timestamp;
                    }
                }

                $this->sliding[$key] = $active;
            }
        }

        $oldest ??= $now;
        $resetAt = $oldest + $rule->decaySeconds;
        $retryAfter = $allowed ? 0 : \max(1, $resetAt - $now);

        return new RateLimitResult(
            $allowed,
            $rule->maxAttempts,
            \max(0, $rule->maxAttempts - $resultUsed),
            $resetAt,
            $retryAfter,
            $resultUsed,
            $rule->algorithm,
            $key,
        );
    }

    private function handleTokenBucket(RateLimitRule $rule, string $key, int $now, bool $consume): RateLimitResult
    {
        $hasState = isset($this->tokenTimestamps[$key]);
        $tokens = $hasState ? $this->tokenTokens[$key] : (float) $rule->maxAttempts;
        $lastRefill = $hasState ? $this->tokenTimestamps[$key] : $now;
        $elapsed = \max(0, $now - $lastRefill);
        $tokens = \min((float) $rule->maxAttempts, $tokens + ($elapsed * $rule->maxAttempts / $rule->decaySeconds));
        $allowed = $tokens + 1e-9 >= $rule->cost;

        if ($consume && $allowed) {
            $tokens = \max(0.0, $tokens - $rule->cost);
        }

        $remaining = \min($rule->maxAttempts, \max(0, (int) \floor($tokens + 1e-9)));
        $used = $rule->maxAttempts - $remaining;
        $resetAt = $now + (int) \ceil(($rule->maxAttempts - $tokens) * $rule->decaySeconds / $rule->maxAttempts);
        $retryAfter = 0;

        if (!$allowed) {
            $retryAfter = \max(1, (int) \ceil(($rule->cost - $tokens) * $rule->decaySeconds / $rule->maxAttempts));
        }

        if ($consume) {
            $this->tokenTokens[$key] = $tokens;
            $this->tokenTimestamps[$key] = $now;
        }

        return new RateLimitResult(
            $allowed,
            $rule->maxAttempts,
            $remaining,
            $resetAt,
            $retryAfter,
            $used,
            $rule->algorithm,
            $key,
        );
    }

    private function resolveNow(?int $now): int
    {
        if ($now !== null) {
            if ($now < 0) {
                throw new InvalidRateLimitException('Rate limit timestamp must not be negative');
            }

            return $now;
        }

        if ($this->clock !== null) {
            $value = ($this->clock)();

            if (!\is_int($value)) {
                throw new InvalidRateLimitException('Rate limit clock must return an integer timestamp');
            }

            if ($value < 0) {
                throw new InvalidRateLimitException('Rate limit timestamp must not be negative');
            }

            return $value;
        }

        return \time();
    }

    private function assertKey(string $key): void
    {
        if (\trim($key) === '') {
            throw new InvalidRateLimitException('Rate limit key must not be empty');
        }
    }
}
