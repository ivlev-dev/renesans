<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests\Fixtures;

use DateTimeImmutable;
use Renesans\MongoDb\Odm\Attribute\Document;
use Renesans\MongoDb\Odm\Attribute\Field;
use Renesans\MongoDb\Odm\Attribute\Id;

#[Document('embedded_docs')]
final class EmbeddedDoc
{
    #[Id]
    public string $id;

    /**
     * @var array<string, mixed>
     */
    #[Field]
    public array $data = [];

    /**
     * @var array<string, mixed>
     */
    #[Field(name: 'meta')]
    public ?array $metadata = null;

    #[Field]
    public ?DateTimeImmutable $seenAt = null;

    #[Field]
    public ?string $optional = null;
}
