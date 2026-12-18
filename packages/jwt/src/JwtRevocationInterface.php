<?php

declare(strict_types=1);

namespace Renesans\Jwt;

interface JwtRevocationInterface
{
    public function isRevoked(Jwt $jwt): bool;

    public function revoke(Jwt $jwt, ?int $ttl = null): void;
}
