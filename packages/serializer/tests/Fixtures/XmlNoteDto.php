<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Fixtures;

use Renesans\Serializer\Attribute\XmlAttribute;
use Renesans\Serializer\Attribute\XmlRoot;
use Renesans\Serializer\Attribute\XmlValue;

#[XmlRoot('note')]
final class XmlNoteDto
{
    #[XmlAttribute]
    public ?string $language = null;

    #[XmlValue]
    public string $text = '';
}
