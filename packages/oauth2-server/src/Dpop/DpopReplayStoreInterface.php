<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Dpop;

interface DpopReplayStoreInterface
{
    public function consume(string $jti, int $expiresAt): bool;

    public function purge(?int $now = null): void;

    public function count(?int $now = null): int;
}
