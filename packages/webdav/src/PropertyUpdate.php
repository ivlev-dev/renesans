<?php

declare(strict_types=1);

namespace Renesans\WebDav;

final readonly class PropertyUpdate
{
    /**
     * @param list<PropertyUpdateItem> $items
     */
    public function __construct(public array $items)
    {
    }
}
