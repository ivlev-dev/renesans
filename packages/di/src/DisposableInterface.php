<?php

declare(strict_types=1);

namespace Renesans\DI;

interface DisposableInterface
{
    public function dispose(): void;
}
