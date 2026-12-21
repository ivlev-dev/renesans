<?php

declare(strict_types=1);

namespace Renesans\RateLimit;

use Closure;

final class InMemoryRateLimitStore implements RateLimitStoreInterface
{
    private const int SWEEP_INTERVAL = 256;

    private const int SLIDING_COMPACT_THRESHOLD = 64;

    /**
     * @var array<string, int>
     */
    private array $fixedUsed = [];

    /**
     * @var array<string, int>
     */
    private array $fixedWindow = [];

    /**
     * @var array<string, int>
     */
    private array $fixedExpiry = [];

    /**
     * @var array<string, array{entries: list<array{0: int, 1: int}>, head: int, used: int, expiresAt: int}>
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

    /**
     * @var array<string, int>
     */
    private array $tokenExpiry = [];

    /**
     * Keys ordered from least recently used to most recently used.
     *
     * @var array<string, true>
     */
    private array $lru = [];

    private int $operationCount = 0;

    private readonly ?Closure $clock;

    private readonly int $maxKeys;

    public function __construct(?Closure $clock = null, int $maxKeys = 10_000)
    {
        if ($maxKeys < 1) {
            throw new InvalidRateLimitException('Rate limit in-memory store max keys must be at least 1');
        }

        $this->clock = $clock;
        $this->maxKeys = $maxKeys;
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
        $this->removeState($key);
    }

    private function handle(RateLimitRule $rule, string $key, int $now, bool $consume): RateLimitResult
    {
        $this->assertKey($key);
        $this->operationCount++;
        $this->purgeKeyIfExpired($key, $now);

        if ($this->operationCount % self::SWEEP_INTERVAL === 0) {
            $this->sweepExpired($now);
        }

        $result = match ($rule->algorithm) {
            RateLimitAlgorithm::FixedWindow => $this->handleFixed($rule, $key, $now, $consume),
            RateLimitAlgorithm::SlidingWindow => $this->handleSliding($rule, $key, $now, $consume),
            RateLimitAlgorithm::TokenBucket => $this->handleTokenBucket($rule, $key, $now, $consume),
        };

        if ($this->hasState($key)) {
            $this->touch($key);
            $this->enforceLimit();
        } else {
            unset($this->lru[$key]);
        }

        return $result;
    }

    private function handleFixed(RateLimitRule $rule, string $key, int $now, bool $consume): RateLimitResult
    {
        $windowStart = \intdiv($now, $rule->decaySeconds) * $rule->decaySeconds;
        $resetAt = $windowStart + $rule->decaySeconds;
        $storedWindow = $this->fixedWindow[$key] ?? null;
        $used = $storedWindow === $windowStart ? ($this->fixedUsed[$key] ?? 0) : 0;
        $allowed = $used + $rule->cost <= $rule->maxAttempts;
        $resultUsed = $allowed && $consume ? $used + $rule->cost : $used;

        if ($consume) {
            if ($storedWindow !== null && $storedWindow !== $windowStart && !$allowed) {
                unset($this->fixedUsed[$key], $this->fixedWindow[$key], $this->fixedExpiry[$key]);
            } else {
                $this->fixedUsed[$key] = $resultUsed;
                $this->fixedWindow[$key] = $windowStart;
                $this->fixedExpiry[$key] = $resetAt;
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
        $this->expireSliding($key, $cutoff);
        $state = $this->sliding[$key] ?? null;
        $used = $state['used'] ?? 0;
        $oldest = $state !== null ? $state['entries'][$state['head']][0] : null;
        $allowed = $used + $rule->cost <= $rule->maxAttempts;
        $resultUsed = $used;

        if ($consume) {
            if ($allowed) {
                $resultUsed = $used + $rule->cost;
                $state = $this->appendSliding($state, $now, $rule->cost, $rule->decaySeconds);
                $this->sliding[$key] = $state;
                $oldest = $state['entries'][$state['head']][0];
            } elseif ($used === 0) {
                unset($this->sliding[$key]);
            } elseif ($state !== null) {
                $latest = $state['entries'][\count($state['entries']) - 1][0];
                $state['expiresAt'] = $latest + $rule->decaySeconds;
                $this->sliding[$key] = $state;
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

    /**
     * @param array{entries: list<array{0: int, 1: int}>, head: int, used: int, expiresAt: int}|null $state
     * @return array{entries: list<array{0: int, 1: int}>, head: int, used: int, expiresAt: int}
     */
    private function appendSliding(?array $state, int $now, int $cost, int $decaySeconds): array
    {
        if ($state === null) {
            return [
                'entries' => [[$now, $cost]],
                'head' => 0,
                'used' => $cost,
                'expiresAt' => $now + $decaySeconds,
            ];
        }

        $entries = $state['entries'];
        $head = $state['head'];
        $count = \count($entries);
        $lastIndex = $count - 1;
        $latest = $entries[$lastIndex][0];

        if ($now >= $latest) {
            if ($now === $latest) {
                $entries[$lastIndex] = [$latest, $entries[$lastIndex][1] + $cost];
            } else {
                $entries[] = [$now, $cost];
            }

            return [
                'entries' => $entries,
                'head' => $head,
                'used' => $state['used'] + $cost,
                'expiresAt' => $now + $decaySeconds,
            ];
        }

        $merged = [];
        $inserted = false;

        for ($index = $head; $index < $count; $index++) {
            $timestamp = $entries[$index][0];
            $entryCost = $entries[$index][1];

            if ($timestamp === $now) {
                $merged[] = [$timestamp, $entryCost + $cost];
                $inserted = true;
                continue;
            }

            if (!$inserted && $now < $timestamp) {
                $merged[] = [$now, $cost];
                $inserted = true;
            }

            $merged[] = [$timestamp, $entryCost];
        }

        if (!$inserted) {
            $merged[] = [$now, $cost];
        }

        $latestIndex = \count($merged) - 1;

        return [
            'entries' => $merged,
            'head' => 0,
            'used' => $state['used'] + $cost,
            'expiresAt' => $merged[$latestIndex][0] + $decaySeconds,
        ];
    }

    private function expireSliding(string $key, int $cutoff): void
    {
        if (!isset($this->sliding[$key])) {
            return;
        }

        $state = $this->sliding[$key];
        $entries = $state['entries'];
        $head = $state['head'];
        $used = $state['used'];
        $lastIndex = \count($entries) - 1;

        while ($head <= $lastIndex && $entries[$head][0] <= $cutoff) {
            $used -= $entries[$head][1];
            $head++;
        }

        if ($used <= 0 || $head > $lastIndex) {
            unset($this->sliding[$key]);

            return;
        }

        if ($head >= self::SLIDING_COMPACT_THRESHOLD && $head * 2 >= \count($entries)) {
            $entries = \array_slice($entries, $head);
            $head = 0;
        }

        $this->sliding[$key] = [
            'entries' => $entries,
            'head' => $head,
            'used' => $used,
            'expiresAt' => $state['expiresAt'],
        ];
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
            $this->tokenExpiry[$key] = $now + $rule->decaySeconds;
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

    private function hasState(string $key): bool
    {
        return isset($this->fixedExpiry[$key])
            || isset($this->sliding[$key])
            || isset($this->tokenExpiry[$key]);
    }

    private function touch(string $key): void
    {
        unset($this->lru[$key]);
        $this->lru[$key] = true;
    }

    private function enforceLimit(): void
    {
        while (\count($this->lru) > $this->maxKeys) {
            foreach ($this->lru as $oldest => $unused) {
                $this->removeState($oldest);
                break;
            }
        }
    }

    private function purgeKeyIfExpired(string $key, int $now): void
    {
        if (isset($this->fixedExpiry[$key]) && $this->fixedExpiry[$key] <= $now) {
            unset($this->fixedUsed[$key], $this->fixedWindow[$key], $this->fixedExpiry[$key]);
        }

        if (isset($this->sliding[$key]) && $this->sliding[$key]['expiresAt'] <= $now) {
            unset($this->sliding[$key]);
        }

        if (isset($this->tokenExpiry[$key]) && $this->tokenExpiry[$key] <= $now) {
            unset($this->tokenTokens[$key], $this->tokenTimestamps[$key], $this->tokenExpiry[$key]);
        }

        if (!$this->hasState($key)) {
            unset($this->lru[$key]);
        }
    }

    private function sweepExpired(int $now): void
    {
        foreach (\array_keys($this->lru) as $key) {
            $this->purgeKeyIfExpired($key, $now);
        }
    }

    private function removeState(string $key): void
    {
        unset(
            $this->fixedUsed[$key],
            $this->fixedWindow[$key],
            $this->fixedExpiry[$key],
            $this->sliding[$key],
            $this->tokenTokens[$key],
            $this->tokenTimestamps[$key],
            $this->tokenExpiry[$key],
            $this->lru[$key],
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
