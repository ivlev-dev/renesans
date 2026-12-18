<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Store;

use Renesans\OAuth2\Server\Model\Client;

final class InMemoryClientStore implements ClientStoreInterface
{
    /**
     * @var array<string, Client>
     */
    private array $clients = [];

    public function save(Client $client): void
    {
        $this->clients[$client->clientId] = $client;
    }

    public function addClient(Client $client): void
    {
        $this->save($client);
    }

    public function find(string $clientId): ?Client
    {
        return $this->clients[$clientId] ?? null;
    }

    public function remove(string $clientId): void
    {
        unset($this->clients[$clientId]);
    }

    public function count(): int
    {
        return count($this->clients);
    }
}
