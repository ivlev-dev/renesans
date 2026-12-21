<?php

declare(strict_types=1);

namespace Renesans\Features\Audit;

final class InMemoryFeatureAuditLog implements FeatureAuditLogInterface
{
    /**
     * @var list<FeatureAuditEvent>
     */
    private array $events = [];

    public function record(FeatureAuditEvent $event): void
    {
        $this->events[] = $event;
    }

    /**
     * @return list<FeatureAuditEvent>
     */
    public function events(): array
    {
        return $this->events;
    }

    public function count(): int
    {
        return count($this->events);
    }

    public function clear(): void
    {
        $this->events = [];
    }
}
