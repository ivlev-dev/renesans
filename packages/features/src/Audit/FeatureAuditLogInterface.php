<?php

declare(strict_types=1);

namespace Renesans\Features\Audit;

interface FeatureAuditLogInterface
{
    public function record(FeatureAuditEvent $event): void;
}
