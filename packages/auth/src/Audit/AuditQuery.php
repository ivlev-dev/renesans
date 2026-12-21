<?php

declare(strict_types=1);

namespace Renesans\Auth\Audit;

use InvalidArgumentException;

final readonly class AuditQuery
{
    public function __construct(
        public ?string $action = null,
        public ?string $actorId = null,
        public ?string $outcome = null,
        public ?string $resource = null,
        public ?int $since = null,
        public ?int $until = null,
        public ?int $limit = null,
        public int $offset = 0,
    ) {
        if ($this->since !== null && $this->since < 0) {
            throw new InvalidArgumentException('Audit query "since" must not be negative.');
        }

        if ($this->until !== null && $this->until < 0) {
            throw new InvalidArgumentException('Audit query "until" must not be negative.');
        }

        if ($this->since !== null && $this->until !== null && $this->since > $this->until) {
            throw new InvalidArgumentException('Audit query "since" must not be greater than "until".');
        }

        if ($this->limit !== null && $this->limit < 0) {
            throw new InvalidArgumentException('Audit query "limit" must not be negative.');
        }

        if ($this->offset < 0) {
            throw new InvalidArgumentException('Audit query "offset" must not be negative.');
        }
    }

    public function matches(AuditEvent $event): bool
    {
        if ($this->action !== null && $event->action !== $this->action) {
            return false;
        }

        if ($this->actorId !== null && $event->actorId !== $this->actorId) {
            return false;
        }

        if ($this->outcome !== null && $event->outcome !== $this->outcome) {
            return false;
        }

        if ($this->resource !== null && $event->resource !== $this->resource) {
            return false;
        }

        if ($this->since !== null && $event->timestamp < $this->since) {
            return false;
        }

        if ($this->until !== null && $event->timestamp > $this->until) {
            return false;
        }

        return true;
    }
}
