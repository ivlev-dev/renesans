<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Fixtures;

use DateTimeImmutable;
use Renesans\Serializer\Attribute\SerializedName;

class PrivateBaseDto
{
    private string $baseCode = 'none';

    public function getBaseCode(): string
    {
        return $this->baseCode;
    }
}

final class PrivateDto extends PrivateBaseDto
{
    private int $id;

    #[SerializedName('full_name')]
    private string $name;

    #[SerializedName('created_at')]
    private ?DateTimeImmutable $createdAt = null;

    public function __construct(int $id = 0, string $name = '', ?DateTimeImmutable $createdAt = null)
    {
        $this->id = $id;
        $this->name = $name;
        $this->createdAt = $createdAt;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCreatedAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }
}
