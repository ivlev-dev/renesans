<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

interface ClaimableWebhookDeliveryStoreInterface extends WebhookDeliveryStoreInterface
{
    public function claim(
        string $deliveryId,
        ?WebhookDeliveryRecord $candidate,
        int $now,
        int $leaseUntil,
    ): ?WebhookDeliveryRecord;
}
