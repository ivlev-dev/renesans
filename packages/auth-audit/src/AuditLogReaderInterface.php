<?php

declare(strict_types=1);

namespace Renesans\Auth\Audit;

interface AuditLogReaderInterface extends AuditLogInterface
{
    /**
     * @return list<AuditEvent>
     */
    public function find(AuditQuery $query = new AuditQuery()): array;

    /**
     * @return iterable<int, AuditEvent>
     */
    public function stream(AuditQuery $query = new AuditQuery()): iterable;
}
