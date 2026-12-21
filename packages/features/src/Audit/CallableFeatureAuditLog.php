<?php

declare(strict_types=1);

namespace Renesans\Features\Audit;

use Closure;

final class CallableFeatureAuditLog implements FeatureAuditLogInterface
{
    /**
     * @var Closure(FeatureAuditEvent): void
     */
    private readonly Closure $sink;

    /**
     * @param callable(FeatureAuditEvent): void $sink
     */
    public function __construct(callable $sink)
    {
        $this->sink = Closure::fromCallable($sink);
    }

    public function record(FeatureAuditEvent $event): void
    {
        ($this->sink)($event);
    }
}
