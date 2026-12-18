<?php

declare(strict_types=1);

namespace Renesans\DI\Internal;

use Renesans\Coroutine\Future;

final class Scope
{
    /** @var array<string, mixed> */
    public array $instances = [];

    /** @var array<string, Future<mixed>> */
    public array $pending = [];

    /** @var list<array{id: string, object: object}> */
    public array $disposables = [];

    /** @var array<int, true> */
    public array $disposableIds = [];

    public bool $disposed = false;

    public function __construct(
        public ?int $coroutineId = null,
    ) {
    }
}
