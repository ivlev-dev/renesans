<?php

declare(strict_types=1);

namespace Renesans\Queue;

interface JobHandlerResolverInterface
{
    public function resolve(string $jobClass): JobHandlerInterface|callable;
}
