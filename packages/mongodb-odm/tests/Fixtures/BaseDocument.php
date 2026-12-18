<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests\Fixtures;

use Renesans\MongoDb\Odm\Attribute\Field;
use Renesans\MongoDb\Odm\Attribute\Id;

abstract class BaseDocument
{
    #[Id]
    protected string $id;

    #[Field(name: 'base_field')]
    protected string $baseField = '';

    public function getId(): string
    {
        return $this->id;
    }

    public function getBaseField(): string
    {
        return $this->baseField;
    }

    public function setBaseField(string $baseField): void
    {
        $this->baseField = $baseField;
    }
}
