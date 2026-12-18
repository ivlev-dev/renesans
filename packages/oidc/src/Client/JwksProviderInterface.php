<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use Renesans\Jwt\Key\KeySet;

interface JwksProviderInterface
{
    public function getKeys(string $jwksUri, bool $forceRefresh = false): KeySet;

    public function clearCache(?string $jwksUri = null): void;
}
