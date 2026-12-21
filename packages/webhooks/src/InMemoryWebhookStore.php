<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

final class InMemoryWebhookStore implements WebhookStoreInterface
{
    /** @var array<string, WebhookEndpoint> */
    private array $endpoints = [];

    public function save(WebhookEndpoint $endpoint): void
    {
        $this->endpoints[$endpoint->id] = $endpoint;
    }

    public function find(string $id): ?WebhookEndpoint
    {
        return $this->endpoints[$id] ?? null;
    }

    public function delete(string $id): bool
    {
        if (!isset($this->endpoints[$id])) {
            return false;
        }

        unset($this->endpoints[$id]);

        return true;
    }

    /**
     * @return list<WebhookEndpoint>
     */
    public function list(): array
    {
        $endpoints = array_values($this->endpoints);
        usort($endpoints, static fn (WebhookEndpoint $a, WebhookEndpoint $b): int => strcmp($a->id, $b->id));

        return $endpoints;
    }

    /**
     * @return list<WebhookEndpoint>
     */
    public function listByEvent(string $event): array
    {
        WebhookEventMatcher::assertValidEventName($event);

        $matched = [];

        foreach ($this->endpoints as $endpoint) {
            if ($endpoint->enabled && $endpoint->matchesEvent($event)) {
                $matched[] = $endpoint;
            }
        }

        usort($matched, static fn (WebhookEndpoint $a, WebhookEndpoint $b): int => strcmp($a->id, $b->id));

        return $matched;
    }

    public function clear(): void
    {
        $this->endpoints = [];
    }
}
