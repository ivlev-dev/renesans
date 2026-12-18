<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Store;

use Renesans\OAuth2\Server\Model\Client;

interface ClientStoreInterface
{
    public function find(string $clientId): ?Client;
}
