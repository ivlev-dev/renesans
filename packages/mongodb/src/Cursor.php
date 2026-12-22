<?php

declare(strict_types=1);

namespace Renesans\MongoDb;

use Renesans\MongoDb\Bson\Int64;
use Renesans\MongoDb\Exception\MongoException;

/**
 * @implements \Iterator<int, array<string, mixed>|null>
 */
final class Cursor implements \Iterator
{
    /** @var list<array<string, mixed>> */
    private array $buffer;

    private int $position = 0;

    private int $cursorId;

    private bool $closed = false;

    /**
     * @param list<array<string, mixed>> $firstBatch
     */
    public function __construct(
        private readonly MongoClient $client,
        private readonly string $database,
        private readonly string $collection,
        array $firstBatch,
        int $cursorId,
        private readonly ?int $batchSize = null,
    ) {
        $this->buffer = $firstBatch;
        $this->cursorId = $cursorId;
    }

    public function rewind(): void
    {
        $this->position = 0;
    }

    public function current(): mixed
    {
        $this->loadIfNeeded();

        return $this->buffer[$this->position] ?? null;
    }

    public function key(): mixed
    {
        return $this->position;
    }

    public function next(): void
    {
        $this->position++;
    }

    public function valid(): bool
    {
        $this->loadIfNeeded();

        return $this->position < \count($this->buffer);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function toArray(): array
    {
        $this->loadIfNeeded();

        if ($this->cursorId === 0) {
            if ($this->position === 0) {
                $this->position = \count($this->buffer);

                return $this->buffer;
            }

            $documents = \array_slice($this->buffer, $this->position);
            $this->position = \count($this->buffer);

            return $documents;
        }

        $documents = [];

        while ($this->valid()) {
            $documents[] = $this->buffer[$this->position];
            $this->position++;
        }

        return $documents;
    }

    public function getId(): int
    {
        return $this->cursorId;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        if ($this->cursorId === 0) {
            return;
        }

        $cursorId = $this->cursorId;
        $this->cursorId = 0;

        try {
            $this->client->command($this->database, [
                'killCursors' => $this->collection,
                'cursors' => [new Int64($cursorId)],
            ]);
        } catch (MongoException) {
            // Best-effort killCursors; the server may already have closed the cursor.
        }
    }

    private function loadIfNeeded(): void
    {
        while ($this->position >= \count($this->buffer) && $this->cursorId !== 0) {
            $this->fetchMore();
        }
    }

    private function fetchMore(): void
    {
        $command = [
            'getMore' => new Int64($this->cursorId),
            'collection' => $this->collection,
        ];

        if ($this->batchSize !== null && $this->batchSize > 0) {
            $command['batchSize'] = $this->batchSize;
        }

        $response = $this->client->command($this->database, $command);
        $cursor = $response['cursor'] ?? null;

        if (!\is_array($cursor)) {
            throw new MongoException('Invalid getMore response: missing cursor document');
        }

        $nextBatch = $cursor['nextBatch'] ?? null;

        if (!\is_array($nextBatch)) {
            throw new MongoException('Invalid getMore response: missing nextBatch');
        }

        foreach ($nextBatch as $document) {
            if (\is_array($document)) {
                $this->buffer[] = $document;
            }
        }

        $id = $cursor['id'] ?? 0;
        $this->cursorId = \is_int($id) ? $id : 0;
    }
}
