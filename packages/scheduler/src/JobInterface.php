<?php

declare(strict_types=1);

namespace Renesans\Scheduler;

use Renesans\Coroutine\Future;

interface JobInterface
{
    /**
     * @return mixed
     */
    public function handle();
}
