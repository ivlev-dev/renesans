<?php

declare(strict_types=1);

namespace Renesans\RateLimit;

use Psr\Http\Message\ServerRequestInterface;

interface RateLimitKeyResolverInterface
{
    public function resolve(ServerRequestInterface $request): string;
}
