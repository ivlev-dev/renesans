<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Streaming\Fixtures;

use Renesans\Serializer\Attribute\XmlAttribute;
use Renesans\Serializer\Attribute\XmlRoot;

#[XmlRoot('item')]
final class StreamXmlItemDto
{
    #[XmlAttribute]
    public int $id;

    public string $name;
}
