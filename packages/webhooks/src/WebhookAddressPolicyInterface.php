<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

/**
 * Optional extension of WebhookUrlPolicyInterface for connection-time IP
 * validation (DNS rebinding protection / IP pinning).
 */
interface WebhookAddressPolicyInterface
{
    /**
     * Returns true when the resolved IP literal is allowed as a webhook target.
     */
    public function isAddressAllowed(string $ip): bool;
}
