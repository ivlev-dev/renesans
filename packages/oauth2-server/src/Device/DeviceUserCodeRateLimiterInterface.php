<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Device;

interface DeviceUserCodeRateLimiterInterface
{
    public function allow(string $key): bool;

    public function recordFailure(string $key): void;

    public function reset(string $key): void;
}
