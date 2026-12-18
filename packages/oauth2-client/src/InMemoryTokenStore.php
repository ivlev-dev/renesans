<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

use InvalidArgumentException;

final class InMemoryTokenStore implements TokenStoreInterface
{
    /**
     * @var array<string, OAuth2Token>
     */
    private array $tokens = [];

    public function get(string $key = 'default'): ?OAuth2Token
    {
        return $this->tokens[$key] ?? null;
    }

    public function save(OAuth2Token $token, string $key = 'default'): void
    {
        $this->validateKey($key);
        $this->tokens[$key] = $token;
    }

    public function clear(string $key = 'default'): void
    {
        unset($this->tokens[$key]);
    }

    public function has(string $key = 'default'): bool
    {
        return isset($this->tokens[$key]);
    }

    private function validateKey(string $key): void
    {
        if (trim($key) === '') {
            throw new InvalidArgumentException('Token store key must not be empty');
        }
    }
}
