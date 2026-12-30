<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Security;

use Closure;
use InvalidArgumentException;

final class InMemoryRateLimiter implements RateLimiterInterface
{
    /**
     * @var array<string, array{windowStart: int, count: int}>
     */
    private array $windows = [];

    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        private readonly int $maxRequests = 60,
        private readonly int $windowSeconds = 60,
        private readonly ?Closure $clock = null,
    ) {
        if ($this->maxRequests < 1) {
            throw new InvalidArgumentException('Max requests must be positive');
        }

        if ($this->windowSeconds < 1) {
            throw new InvalidArgumentException('Rate limit window must be positive');
        }
    }

    public function allow(string $key): bool
    {
        $now = $this->clock === null ? time() : ($this->clock)();
        $window = $this->windows[$key] ?? null;

        if ($window === null || $now - $window['windowStart'] >= $this->windowSeconds) {
            $this->windows[$key] = ['windowStart' => $now, 'count' => 1];

            return true;
        }

        if ($window['count'] >= $this->maxRequests) {
            return false;
        }

        $this->windows[$key] = ['windowStart' => $window['windowStart'], 'count' => $window['count'] + 1];

        return true;
    }
}
