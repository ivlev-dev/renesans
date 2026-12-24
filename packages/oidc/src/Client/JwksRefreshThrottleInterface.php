<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

interface JwksRefreshThrottleInterface
{
    public function reserveRefresh(string $jwksUri, int $now, int $cooldownSeconds): bool;
}
