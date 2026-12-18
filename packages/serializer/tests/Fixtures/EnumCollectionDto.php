<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Fixtures;

use Renesans\Serializer\Attribute\CollectionOf;

final class EnumCollectionDto
{
    #[CollectionOf(StatusEnum::class)]
    public array $statuses = [];

    #[CollectionOf(PriorityEnum::class)]
    public array $priorities = [];
}
