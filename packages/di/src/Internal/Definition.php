<?php

declare(strict_types=1);

namespace Renesans\DI\Internal;

use Renesans\DI\Lifetime;

final class Definition
{
    public const KIND_VALUE = 0;
    public const KIND_CLASS = 1;
    public const KIND_FACTORY = 2;

    /** @var list<ParameterDescriptor>|null */
    public ?array $plan = null;

    /**
     * @param (callable|null) $factory
     */
    public function __construct(
        public readonly string $id,
        public readonly int $kind,
        public readonly Lifetime $lifetime,
        public readonly ?string $class = null,
        public readonly mixed $factory = null,
        public readonly mixed $value = null,
    ) {
    }
}
