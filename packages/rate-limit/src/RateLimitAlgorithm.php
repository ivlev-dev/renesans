<?php

declare(strict_types=1);

namespace Renesans\RateLimit;

enum RateLimitAlgorithm: string
{
    case FixedWindow = 'fixed';
    case SlidingWindow = 'sliding';
    case TokenBucket = 'token_bucket';
}
