<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

final class InMemoryWebhookReplayStore implements WebhookReplayStoreInterface
{
    /** @var array<string, int> webhook id => expiry timestamp */
    private array $seen = [];

    public function remember(string $webhookId, int $now, int $ttlSeconds): bool
    {
        foreach ($this->seen as $id => $expiresAt) {
            if ($expiresAt <= $now) {
                unset($this->seen[$id]);
            }
        }

        if (isset($this->seen[$webhookId]) && $this->seen[$webhookId] > $now) {
            return false;
        }

        $this->seen[$webhookId] = $now + max(1, $ttlSeconds);

        return true;
    }
}
