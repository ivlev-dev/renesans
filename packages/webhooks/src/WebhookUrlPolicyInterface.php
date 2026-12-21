<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

interface WebhookUrlPolicyInterface
{
    /**
     * @throws \Renesans\Webhooks\Exception\WebhookUrlBlockedException
     */
    public function assertAllowed(string $url): void;

    public function isAllowed(string $url): bool;
}
