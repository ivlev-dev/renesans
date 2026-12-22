<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

use InvalidArgumentException;

/**
 * Bounded RFC 7540 priority state storage shared by HTTP/2 stacks.
 */
final class PriorityStore
{
    public const int DEFAULT_MAX_ENTRIES = 256;

    /** @var array<int, array{dependency: int, weight: int}> */
    private array $priorities = [];

    public function __construct(
        private readonly int $maxEntries = self::DEFAULT_MAX_ENTRIES,
    ) {
        if ($maxEntries < 1) {
            throw new InvalidArgumentException('Priority store size must be positive');
        }
    }

    public function update(int $streamId, int $dependency, int $weight): void
    {
        if (!isset($this->priorities[$streamId]) && \count($this->priorities) >= $this->maxEntries) {
            $oldest = \array_key_first($this->priorities);

            if ($oldest !== null) {
                unset($this->priorities[$oldest]);
            }
        }

        $this->priorities[$streamId] = [
            'dependency' => $dependency,
            'weight' => $weight,
        ];
    }

    public function remove(int $streamId): void
    {
        unset($this->priorities[$streamId]);
    }

    /**
     * @return array<int, array{dependency: int, weight: int}>
     */
    public function all(): array
    {
        return $this->priorities;
    }

    public function count(): int
    {
        return \count($this->priorities);
    }

    public function clear(): void
    {
        $this->priorities = [];
    }
}
