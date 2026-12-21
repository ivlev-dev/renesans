<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use Closure;
use InvalidArgumentException;

final class InMemoryWebhookQueue implements WebhookQueueInterface
{
    /** @var array<string, array{job: WebhookDeliveryJob, availableAt: int, sequence: int}> */
    private array $jobs = [];

    private int $sequence = 0;

    /** @var Closure(): int */
    private readonly Closure $clock;

    public function __construct(?callable $clock = null)
    {
        $clock = $clock === null ? static fn (): int => time() : Closure::fromCallable($clock);
        /** @var Closure(): int $clock */
        $this->clock = $clock;
    }

    public function push(WebhookDeliveryJob $job, int $delaySeconds = 0): string
    {
        if ($delaySeconds < 0) {
            throw new InvalidArgumentException('Webhook queue delay must not be negative');
        }

        if (isset($this->jobs[$job->deliveryId])) {
            return $job->deliveryId;
        }

        $this->jobs[$job->deliveryId] = [
            'job' => $job,
            'availableAt' => ($this->clock)() + $delaySeconds,
            'sequence' => $this->sequence++,
        ];

        return $job->deliveryId;
    }

    public function pop(?int $now = null): ?WebhookDeliveryJob
    {
        $current = $now ?? ($this->clock)();
        $selectedId = null;
        $selectedSequence = PHP_INT_MAX;

        foreach ($this->jobs as $id => $entry) {
            if ($entry['availableAt'] > $current) {
                continue;
            }

            if ($entry['sequence'] < $selectedSequence) {
                $selectedId = $id;
                $selectedSequence = $entry['sequence'];
            }
        }

        if ($selectedId === null) {
            return null;
        }

        $job = $this->jobs[$selectedId]['job'];
        unset($this->jobs[$selectedId]);

        return $job;
    }

    /**
     * @return list<WebhookDeliveryJob>
     */
    public function jobs(): array
    {
        $entries = array_values($this->jobs);
        usort($entries, static fn (array $a, array $b): int => $a['sequence'] <=> $b['sequence']);

        return array_map(static fn (array $entry): WebhookDeliveryJob => $entry['job'], $entries);
    }

    public function count(): int
    {
        return count($this->jobs);
    }

    public function clear(): void
    {
        $this->jobs = [];
    }
}
