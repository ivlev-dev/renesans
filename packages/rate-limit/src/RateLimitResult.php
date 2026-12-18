<?php

declare(strict_types=1);

namespace Renesans\RateLimit;

final readonly class RateLimitResult
{
    public function __construct(
        public bool $allowed,
        public int $limit,
        public int $remaining,
        public int $resetAt,
        public int $retryAfter,
        public int $used,
        public RateLimitAlgorithm $algorithm,
        public string $key,
    ) {
        if ($limit < 1) {
            throw new InvalidRateLimitException('Rate limit must be at least 1');
        }

        if ($remaining < 0 || $remaining > $limit) {
            throw new InvalidRateLimitException('Rate limit remaining must be between 0 and limit');
        }

        if ($resetAt < 0) {
            throw new InvalidRateLimitException('Rate limit resetAt must not be negative');
        }

        if ($retryAfter < 0) {
            throw new InvalidRateLimitException('Rate limit retryAfter must not be negative');
        }

        if ($used < 0) {
            throw new InvalidRateLimitException('Rate limit used must not be negative');
        }

        if (!$allowed && $retryAfter < 1) {
            throw new InvalidRateLimitException('Rate limit retryAfter must be at least 1 when limited');
        }

        if ($allowed && $retryAfter !== 0) {
            throw new InvalidRateLimitException('Rate limit retryAfter must be 0 when allowed');
        }

        if ($key === '' || ($key[0] <= ' ' && \trim($key) === '')) {
            throw new InvalidRateLimitException('Rate limit result key must not be empty');
        }
    }

    public function isAllowed(): bool
    {
        return $this->allowed;
    }

    public function isLimited(): bool
    {
        return !$this->allowed;
    }

    /**
     * @return array<string, string>
     */
    public function headers(bool $includeLegacy = false): array
    {
        return RateLimitHeaders::build($this, $includeLegacy);
    }
}
