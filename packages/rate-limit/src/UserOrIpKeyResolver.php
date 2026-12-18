<?php

declare(strict_types=1);

namespace Renesans\RateLimit;

use Closure;
use Psr\Http\Message\ServerRequestInterface;

final class UserOrIpKeyResolver implements RateLimitKeyResolverInterface
{
    /**
     * @var (Closure(ServerRequestInterface): (string|int|null))|null
     */
    private readonly ?Closure $userIdResolver;

    private readonly RateLimitKeyResolverInterface $fallback;

    private readonly bool $hasAuthContext;

    /**
     * @param (callable(ServerRequestInterface): (string|int|null))|null $userIdResolver
     */
    public function __construct(
        ?callable $userIdResolver = null,
        ?RateLimitKeyResolverInterface $fallback = null,
    ) {
        $this->userIdResolver = $userIdResolver !== null ? Closure::fromCallable($userIdResolver) : null;
        $this->fallback = $fallback ?? new ClientIpKeyResolver();
        $this->hasAuthContext = $this->userIdResolver === null && \class_exists(\Renesans\Auth\AuthContext::class);
    }

    public function resolve(ServerRequestInterface $request): string
    {
        $userId = $this->resolveUserId($request);

        if ($userId !== null) {
            $normalized = \trim((string) $userId);

            if ($normalized !== '') {
                return 'user:' . $normalized;
            }
        }

        return $this->fallback->resolve($request);
    }

    private function resolveUserId(ServerRequestInterface $request): string|int|null
    {
        if ($this->userIdResolver !== null) {
            return ($this->userIdResolver)($request);
        }

        if ($this->hasAuthContext) {
            $context = $request->getAttribute(\Renesans\Auth\AuthContext::class);

            if ($context instanceof \Renesans\Auth\AuthContext && $context->isAuthenticated()) {
                return $context->id();
            }
        }

        $attribute = $request->getAttribute('user_id');

        return \is_string($attribute) || \is_int($attribute) ? $attribute : null;
    }
}
