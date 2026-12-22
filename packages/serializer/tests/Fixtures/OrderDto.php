<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Fixtures;

use Renesans\Serializer\Attribute\CollectionOf;

final class OrderDto
{
    public string $number;

    /** @var list<OrderItemDto> */
    #[CollectionOf(OrderItemDto::class)]
    public array $items = [];
}
