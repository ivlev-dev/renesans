<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Security;

interface RateLimiterInterface
{
    public function allow(string $key): bool;
}
