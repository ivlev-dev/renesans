<?php

declare(strict_types=1);

namespace Renesans\Auth\Audit;

final class InMemoryAuditLog implements AuditLogReaderInterface
{
    /**
     * @var list<AuditEvent>
     */
    private array $events = [];

    public function record(AuditEvent $event): void
    {
        $this->events[] = $event;
    }

    public function find(AuditQuery $query = new AuditQuery()): array
    {
        $matched = [];

        foreach ($this->events as $event) {
            if ($query->matches($event)) {
                $matched[] = $event;
            }
        }

        if ($query->offset > 0) {
            $matched = array_slice($matched, $query->offset);
        }

        if ($query->limit !== null) {
            $matched = array_slice($matched, 0, $query->limit);
        }

        return $matched;
    }

    public function stream(AuditQuery $query = new AuditQuery()): iterable
    {
        return $this->find($query);
    }

    /**
     * @return list<AuditEvent>
     */
    public function all(): array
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
