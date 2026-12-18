<?php

declare(strict_types=1);

namespace Renesans\RateLimit;

use Closure;

final readonly class RateLimitMiddlewareOptions
{
    /**
     * @var (Closure(\Psr\Http\Message\ServerRequestInterface, RateLimitResult): mixed)|null
     */
    private ?Closure $onExceeded;

    /**
     * @param callable|null $onExceeded
     */
    public function __construct(
        public bool $includeLegacyHeaders = false,
        public bool $skipOptions = false,
        public string $keyPrefix = 'rate_limit:',
        ?callable $onExceeded = null,
    ) {
        $this->onExceeded = $onExceeded !== null ? Closure::fromCallable($onExceeded) : null;
    }

    /**
     * @return (Closure(\Psr\Http\Message\ServerRequestInterface, RateLimitResult): \Psr\Http\Message\ResponseInterface)|null
     */
    public function onExceeded(): ?Closure
    {
        return $this->onExceeded;
    }
}
