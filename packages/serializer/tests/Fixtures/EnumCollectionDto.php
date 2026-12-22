<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Fixtures;

use Renesans\Serializer\Attribute\CollectionOf;

final class EnumCollectionDto
{
    /** @var list<StatusEnum> */
    #[CollectionOf(StatusEnum::class)]
    public array $statuses = [];

    /** @var list<PriorityEnum> */
    #[CollectionOf(PriorityEnum::class)]
    public array $priorities = [];
}
