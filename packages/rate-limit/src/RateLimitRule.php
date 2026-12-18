<?php

declare(strict_types=1);

namespace Renesans\RateLimit;

final readonly class RateLimitRule
{
    public function __construct(
        public string $key,
        public int $maxAttempts,
        public int $decaySeconds,
        public RateLimitAlgorithm $algorithm = RateLimitAlgorithm::FixedWindow,
        public int $cost = 1,
    ) {
        if ($key === '' || ($key[0] <= ' ' && \trim($key) === '')) {
            throw new InvalidRateLimitException('Rate limit rule key must not be empty');
        }

        if ($maxAttempts < 1) {
            throw new InvalidRateLimitException('Rate limit max attempts must be at least 1');
        }

        if ($decaySeconds < 1) {
            throw new InvalidRateLimitException('Rate limit decay seconds must be at least 1');
        }

        if ($cost < 1) {
            throw new InvalidRateLimitException('Rate limit cost must be at least 1');
        }
    }

    public function bucketKey(string $subject): string
    {
        if ($subject === '' || ($subject[0] <= ' ' && \trim($subject) === '')) {
            throw new InvalidRateLimitException('Rate limit key must not be empty');
        }

        return $this->key . ':' . $subject;
    }
}
