<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Broadcast;

interface ActiveSubscriptionBridgeInterface
{
    public function hasActiveSubscription(string $channel): bool;
}
