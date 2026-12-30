<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

final class InMemoryOidcAuthorizationStateStore implements PeekableOidcAuthorizationStateStoreInterface
{
    /**
     * @var array<string, OidcAuthorizationState>
     */
    private array $states = [];

    public function save(OidcAuthorizationState $state): void
    {
        $this->states[$state->state] = $state;
    }

    public function peek(string $state, ?int $now = null): ?OidcAuthorizationState
    {
        $stored = $this->states[$state] ?? null;

        if ($stored === null) {
            return null;
        }

        if ($stored->isExpired($now)) {
            unset($this->states[$state]);

            return null;
        }

        return $stored;
    }

    public function consume(string $state, ?int $now = null): ?OidcAuthorizationState
    {
        $stored = $this->states[$state] ?? null;

        if ($stored === null) {
            return null;
        }

        unset($this->states[$state]);

        if ($stored->isExpired($now)) {
            return null;
        }

        return $stored;
    }

    public function cleanup(?int $now = null): int
    {
        $removed = 0;

        foreach ($this->states as $key => $state) {
            if ($state->isExpired($now)) {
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
