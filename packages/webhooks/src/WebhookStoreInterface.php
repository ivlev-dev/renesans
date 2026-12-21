<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

interface WebhookStoreInterface
{
    public function save(WebhookEndpoint $endpoint): void;

    public function find(string $id): ?WebhookEndpoint;

    public function delete(string $id): bool;

    /**
     * @return list<WebhookEndpoint>
     */
    public function list(): array;

    /**
     * Returns enabled endpoints whose patterns match the event.
     *
     * @return list<WebhookEndpoint>
     */
    public function listByEvent(string $event): array;
}
