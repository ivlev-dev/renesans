<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Fixtures;

final class ReadonlyDto
{
    public function __construct(
        public readonly string $name,
        public readonly ?int $age = null,
    ) {
    }
}
