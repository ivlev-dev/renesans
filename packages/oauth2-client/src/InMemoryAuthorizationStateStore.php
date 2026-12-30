<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

use InvalidArgumentException;

final class InMemoryAuthorizationStateStore implements PeekableAuthorizationStateStoreInterface
{
    /**
     * @var array<string, AuthorizationState>
     */
    private array $states = [];

    public function __construct(
        private readonly int $ttl = 600,
    ) {
        if ($ttl <= 0) {
            throw new InvalidArgumentException('State TTL must be positive');
        }
    }

    public function save(AuthorizationState $state): void
    {
        $this->states[$state->state] = $state;
    }

    public function peek(string $state, ?int $now = null): ?AuthorizationState
    {
        $current = $now ?? time();
        $stored = $this->states[$state] ?? null;

        if ($stored === null) {
            return null;
        }

        if ($stored->isExpired($current) || $current >= $stored->createdAt + $this->ttl) {
            unset($this->states[$state]);

            return null;
        }

        return $stored;
    }

    public function consume(string $state, ?int $now = null): ?AuthorizationState
    {
        $current = $now ?? time();
        $stored = $this->states[$state] ?? null;

        if ($stored === null) {
            return null;
        }

        unset($this->states[$state]);

        if ($stored->isExpired($current) || $current >= $stored->createdAt + $this->ttl) {
            return null;
        }

        return $stored;
    }

    public function cleanup(?int $now = null): int
    {
        $current = $now ?? time();
        $removed = 0;

        foreach ($this->states as $key => $state) {
            if ($state->isExpired($current) || $current >= $state->createdAt + $this->ttl) {
                unset($this->states[$key]);
                $removed++;
            }
        }

        return $removed;
    }

    public function count(?int $now = null): int
    {
        $this->cleanup($now);

        return count($this->states);
    }
}
