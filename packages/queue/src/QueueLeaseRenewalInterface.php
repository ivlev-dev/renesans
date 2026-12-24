<?php

declare(strict_types=1);

namespace Renesans\Queue;

interface QueueLeaseRenewalInterface
{
    public function renew(QueueMessage $message, int $now, int $visibilityTimeout): int;
}
