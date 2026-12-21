<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

interface WebhookQueueInterface
{
    /**
     * Enqueues a delivery job; returns the queue message id. Implementations should be
     * idempotent by deliveryId.
     */
    public function push(WebhookDeliveryJob $job, int $delaySeconds = 0): string;
}
