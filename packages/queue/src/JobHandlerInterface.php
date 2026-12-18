<?php

declare(strict_types=1);

namespace Renesans\Queue;

use Renesans\Coroutine\Future;

interface JobHandlerInterface
{
    /**
     * @param array<string, mixed> $payload
     * @return Future<mixed>|mixed
     */
    public function handle(array $payload, QueueMessage $message): mixed;
}
