<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

interface TokenStoreInterface
{
    public function get(string $key = 'default'): ?OAuth2Token;

    public function save(OAuth2Token $token, string $key = 'default'): void;

    public function clear(string $key = 'default'): void;
}
