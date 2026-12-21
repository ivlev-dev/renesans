<?php

declare(strict_types=1);

namespace Renesans\Http\Routing;

use Closure;
use ReflectionFunctionAbstract;

final class ResolvedController
{
    public function __construct(
        private readonly ReflectionFunctionAbstract $reflection,
        private readonly Closure $invoker,
    ) {
    }

    public function getReflection(): ReflectionFunctionAbstract
    {
        return $this->reflection;
    }

    /**
     * @param list<mixed> $arguments
     */
    public function invoke(array $arguments): mixed
    {
        return ($this->invoker)(...$arguments);
    }
}
