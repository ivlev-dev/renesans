<?php

declare(strict_types=1);

namespace Renesans\Auth\Audit;

interface AuditLogInterface
{
    public function record(AuditEvent $event): void;
}
