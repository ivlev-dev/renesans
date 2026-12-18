<?php

declare(strict_types=1);

namespace Renesans\DI;

use Renesans\Coroutine\Future;

interface AsyncDisposableInterface
{
    /**
     * @return Future<void>
     */
    public function disposeAsync(): Future;
}
