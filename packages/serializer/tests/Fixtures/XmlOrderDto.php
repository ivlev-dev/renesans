<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Fixtures;

use Renesans\Serializer\Attribute\XmlAttribute;
use Renesans\Serializer\Attribute\XmlList;
use Renesans\Serializer\Attribute\XmlRoot;

#[XmlRoot('order')]
final class XmlOrderDto
{
    #[XmlAttribute]
    public int $id;

    #[XmlList('item')]
    public array $items = [];

    #[XmlList('link', 'links')]
    public array $links = [];

    public ?PriorityEnum $priority = null;
}
