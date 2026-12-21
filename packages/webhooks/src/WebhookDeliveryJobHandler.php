<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

/**
 * Queue-agnostic handler for WebhookDeliveryJob::HANDLER payloads.
 * Register it as a handler in renesans/queue (or any other queue) without
 * adding a hard dependency on a specific queue implementation.
 */
final class WebhookDeliveryJobHandler
{
    public function __construct(private readonly WebhookDispatcher $dispatcher)
    {
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public function handle(array $payload): DeliveryResult
    {
        return $this->dispatcher->deliverJob(WebhookDeliveryJob::fromArray($payload));
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public function __invoke(array $payload, mixed ...$context): DeliveryResult
    {
        return $this->handle($payload);
    }
}
