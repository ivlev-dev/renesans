<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Fixtures;

use DateTimeImmutable;
use Renesans\Serializer\Attribute\CollectionOf;
use Renesans\Serializer\Attribute\DateTimeFormat;
use Renesans\Serializer\Attribute\XmlAttribute;
use Renesans\Serializer\Attribute\XmlList;
use Renesans\Serializer\Attribute\XmlRoot;

#[XmlRoot('user')]
final class XmlUserDto
{
    #[XmlAttribute]
    public int $id;

    #[XmlAttribute('lang')]
    public string $language = 'en';

    public string $name;

    /** @var list<TagDto> */
    #[XmlList('tag', 'tags')]
    #[CollectionOf(TagDto::class)]
    public array $tags = [];

    public ?StatusEnum $status = null;

    #[DateTimeFormat('Y-m-d')]
    public ?DateTimeImmutable $createdAt = null;
}
