<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3\Internal;

use Renesans\Quic\Http3\Http3Priority;

/**
 * Priority map and deferred write queue for HTTP/3 streams.
 *
 * @internal
 */
final class Http3WriteScheduler
{
    /** @var array<int, Http3Priority> Stream ID => local/active priority. */
    private array $streamPriorities = [];

    /** @var list<array{streamId: int, data: string, fin: bool, priority: Http3Priority, sequence: int}> */
    private array $pendingWrites = [];

    private int $pendingWriteSequence = 0;

    public function setPriority(int $streamId, Http3Priority $priority): void
    {
        $this->streamPriorities[$streamId] = $priority;

        foreach ($this->pendingWrites as $index => $entry) {
            if ($entry['streamId'] === $streamId) {
                $this->pendingWrites[$index]['priority'] = $priority;
            }
        }

        $this->sortPendingWrites();
    }

    public function recordPriority(int $streamId, Http3Priority $priority): void
    {
        $this->streamPriorities[$streamId] = $priority;
    }

    public function priority(int $streamId): Http3Priority
    {
        return $this->streamPriorities[$streamId] ?? Http3Priority::default();
    }

    public function queue(int $streamId, string $data, bool $fin): Http3Priority
    {
        $priority = $this->priority($streamId);
        $this->pendingWrites[] = [
            'streamId' => $streamId,
            'data' => $data,
            'fin' => $fin,
            'priority' => $priority,
            'sequence' => $this->pendingWriteSequence++,
        ];
        $this->sortPendingWrites();

        return $priority;
    }

    /**
     * @return list<int>
     */
    public function pendingStreamIds(): array
    {
        return \array_map(
            static fn (array $entry): int => $entry['streamId'],
            $this->pendingWrites,
        );
    }

    /**
     * @return list<array{streamId: int, data: string, fin: bool, priority: Http3Priority, sequence: int}>
     */
    public function drain(): array
    {
        $writes = $this->pendingWrites;
        $this->pendingWrites = [];

        return $writes;
    }

    private function sortPendingWrites(): void
    {
        \usort($this->pendingWrites, static function (array $left, array $right): int {
            $urgency = $left['priority']->urgency <=> $right['priority']->urgency;

            if ($urgency !== 0) {
                return $urgency;
            }

            $incremental = ($left['priority']->incremental ? 1 : 0) <=> ($right['priority']->incremental ? 1 : 0);

            if ($incremental !== 0) {
                return $incremental;
            }

            return $left['sequence'] <=> $right['sequence'];
        });
    }
}
