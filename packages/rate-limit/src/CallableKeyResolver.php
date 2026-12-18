<?php

declare(strict_types=1);

namespace Renesans\RateLimit;

use Closure;
use Psr\Http\Message\ServerRequestInterface;

final class CallableKeyResolver implements RateLimitKeyResolverInterface
{
    /**
     * @var Closure(ServerRequestInterface): mixed
     */
    private readonly Closure $resolver;

    /**
     * @param callable(ServerRequestInterface): mixed $resolver
     */
    public function __construct(callable $resolver)
    {
        $this->resolver = Closure::fromCallable($resolver);
    }

    public function resolve(ServerRequestInterface $request): string
    {
        $value = ($this->resolver)($request);

        if (!\is_string($value) && !\is_int($value)) {
            throw new InvalidRateLimitException('Rate limit key resolver must return a string or integer');
        }

        $key = \trim((string) $value);

        if ($key === '') {
            throw new InvalidRateLimitException('Rate limit key resolver returned an empty key');
        }

        return $key;
    }
}
