<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use InvalidArgumentException;

final readonly class WebhookDeliveryJob
{
    public const string HANDLER = 'webhooks.deliver';

    public function __construct(
        public string $deliveryId,
        public string $webhookId,
        public string $endpointId,
        public string $event,
        public string $payload,
        public int $maxAttempts,
        public int $createdAt,
    ) {
        WebhookId::assertValid($deliveryId, 'Webhook delivery id');
        WebhookId::assertValid($webhookId, 'Webhook id');
        WebhookId::assertValid($endpointId, 'Webhook endpoint id');
        WebhookEventMatcher::assertValidEventName($event);

        if ($payload === '') {
            throw new InvalidArgumentException('Webhook delivery payload must not be empty');
        }

        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('Webhook delivery job maxAttempts must be at least 1');
        }

        if ($createdAt < 0) {
            throw new InvalidArgumentException('Webhook delivery job createdAt must not be negative');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'delivery_id' => $this->deliveryId,
            'webhook_id' => $this->webhookId,
            'endpoint_id' => $this->endpointId,
            'event' => $this->event,
            'payload' => $this->payload,
            'max_attempts' => $this->maxAttempts,
            'created_at' => $this->createdAt,
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $deliveryId = $data['delivery_id'] ?? null;
        $webhookId = $data['webhook_id'] ?? null;
        $endpointId = $data['endpoint_id'] ?? null;
        $event = $data['event'] ?? null;
        $payload = $data['payload'] ?? null;
        $maxAttempts = $data['max_attempts'] ?? null;
        $createdAt = $data['created_at'] ?? null;

        if (!is_string($deliveryId) || !is_string($webhookId) || !is_string($endpointId) || !is_string($event) || !is_string($payload)) {
            throw new InvalidArgumentException('Webhook delivery job string fields must be strings');
        }

        if (!is_int($maxAttempts) || !is_int($createdAt)) {
            throw new InvalidArgumentException('Webhook delivery job max_attempts and created_at must be integers');
        }

        return new self(
            deliveryId: $deliveryId,
            webhookId: $webhookId,
            endpointId: $endpointId,
            event: $event,
            payload: $payload,
            maxAttempts: $maxAttempts,
            createdAt: $createdAt,
        );
    }

    public function handle(WebhookDispatcher $dispatcher): DeliveryResult
    {
        return $dispatcher->deliverJob($this);
    }
}
