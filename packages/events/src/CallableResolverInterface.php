<?php

declare(strict_types=1);

namespace Renesans\Events;

interface CallableResolverInterface
{
    public function resolve(callable|string $listener): callable;
}
