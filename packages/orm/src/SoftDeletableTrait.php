<?php

declare(strict_types=1);

namespace Renesans\Orm;

use DateTimeImmutable;
use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Attribute\SoftDelete;

trait SoftDeletableTrait
{
    #[SoftDelete]
    #[Column(type: 'datetime', nullable: true)]
    private ?DateTimeImmutable $deletedAt = null;

    public function getDeletedAt(): ?DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function setDeletedAt(?DateTimeImmutable $deletedAt): void
    {
        $this->deletedAt = $deletedAt;
    }

    public function isDeleted(): bool
    {
        return $this->deletedAt !== null;
    }
}
