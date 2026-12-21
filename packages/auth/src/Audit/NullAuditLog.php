<?php

declare(strict_types=1);

namespace Renesans\Auth\Audit;

final class NullAuditLog implements AuditLogReaderInterface
{
    public function record(AuditEvent $event): void
    {
    }

    public function find(AuditQuery $query = new AuditQuery()): array
    {
        return [];
    }

    public function stream(AuditQuery $query = new AuditQuery()): iterable
    {
        return [];
    }
}
