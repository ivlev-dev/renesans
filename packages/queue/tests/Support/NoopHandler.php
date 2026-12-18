<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests\Support;

use Renesans\Queue\JobHandlerInterface;
use Renesans\Queue\QueueMessage;

final class NoopHandler implements JobHandlerInterface
{
    public function handle(array $payload, QueueMessage $message): mixed
    {
        return null;
    }
}
