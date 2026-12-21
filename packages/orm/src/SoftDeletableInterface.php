<?php

declare(strict_types=1);

namespace Renesans\Orm;

use DateTimeImmutable;

interface SoftDeletableInterface
{
    public function getDeletedAt(): ?DateTimeImmutable;

    public function setDeletedAt(?DateTimeImmutable $deletedAt): void;

    public function isDeleted(): bool;
}
