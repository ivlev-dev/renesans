<?php

declare(strict_types=1);

namespace Renesans\Security;

use Psr\Http\Message\ServerRequestInterface;
use Renesans\RateLimit\RateLimitKeyResolverInterface;

final readonly class ClientIpRateLimitKeyResolver implements RateLimitKeyResolverInterface
{
    private ClientIpResolver $clientIpResolver;

    public function __construct(?ClientIpResolver $clientIpResolver = null)
    {
        $this->clientIpResolver = $clientIpResolver ?? new ClientIpResolver();
    }

    public function resolve(ServerRequestInterface $request): string
    {
        return $this->clientIpResolver->clientIp($request);
    }
}
