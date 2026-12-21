<?php

declare(strict_types=1);

namespace Renesans\Auth\Audit;

use Closure;

final class CallableAuditLog implements AuditLogInterface
{
    /**
     * @var Closure(AuditEvent): void
     */
    private readonly Closure $sink;

    /**
     * @param callable(AuditEvent): void $sink
     */
    public function __construct(callable $sink)
    {
        $this->sink = Closure::fromCallable($sink);
    }

    public function record(AuditEvent $event): void
    {
        ($this->sink)($event);
    }
}
