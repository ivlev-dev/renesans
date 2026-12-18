<?php

declare(strict_types=1);

namespace Renesans\Queue;

use Renesans\Coroutine\Future;

interface JobInterface
{
    /**
     * @return array<string, mixed>
     */
    public function payload(): array;

    /**
     * @return Future<mixed>|mixed
     */
    public function handle(): mixed;
}
