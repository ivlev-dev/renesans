<?php

declare(strict_types=1);

namespace Renesans\Queue;

final readonly class ReservedJob
{
    public function __construct(
        public QueueMessage $message,
        public string $reservationToken,
        public int $reservedUntil,
        public int $attempts,
    ) {
    }
}
