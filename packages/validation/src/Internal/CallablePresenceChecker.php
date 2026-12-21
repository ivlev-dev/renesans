<?php

declare(strict_types=1);

namespace Renesans\Validation\Internal;

use Closure;
use InvalidArgumentException;
use Renesans\Validation\PresenceCheckerInterface;

final readonly class CallablePresenceChecker implements PresenceCheckerInterface
{
    /** @var Closure(string, string, mixed, ?string, mixed): mixed */
    private Closure $callback;

    public function __construct(callable $callback)
    {
        $this->callback = Closure::fromCallable($callback);
    }

    public function exists(
        string $resource,
        string $column,
        mixed $value,
        ?string $ignoreColumn = null,
        mixed $ignoreValue = null,
    ): bool {
        $result = ($this->callback)($resource, $column, $value, $ignoreColumn, $ignoreValue);

        if (!is_bool($result)) {
            throw new InvalidArgumentException('Presence checker callable must return a boolean');
        }

        return $result;
    }
}
