<?php

declare(strict_types=1);

namespace Renesans\MongoDb;

use Renesans\MongoDb\Exception\MongoException;

final class Database
{
    public function __construct(
        private readonly MongoClient $client,
        private readonly string $name,
    ) {
        if ($name === '') {
            throw new \InvalidArgumentException('MongoDB database name must not be empty');
        }
    }

    public function name(): string
    {
        return $this->name;
    }

    public function collection(string $name): Collection
    {
        return new Collection($this->client, $this->name, $name);
    }

    /**
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    public function command(array $command): array
    {
        return $this->client->command($this->name, $command);
    }

    /**
     * @return list<string>
     */
    public function listCollections(): array
    {
        $response = $this->command([
            'listCollections' => 1,
            'cursor' => new \stdClass(),
        ]);

        $cursor = $response['cursor'] ?? null;

        if (!\is_array($cursor)) {
            throw new MongoException('Invalid listCollections response: missing cursor document');
        }

        $firstBatch = $cursor['firstBatch'] ?? [];
        $cursorId = $cursor['id'] ?? 0;

        if (!\is_array($firstBatch) || !\is_int($cursorId)) {
            throw new MongoException('Invalid listCollections cursor document');
        }

        $cursor = new Cursor(
            $this->client,
            $this->name,
            '$cmd.listCollections',
            \array_values($firstBatch),
            $cursorId,
        );

        $names = [];

        try {
            foreach ($cursor as $document) {
                if (\is_array($document) && isset($document['name']) && \is_string($document['name'])) {
                    $names[] = $document['name'];
                }
            }
        } finally {
            $cursor->close();
        }

        return $names;
    }

    public function drop(): void
    {
        $this->command(['dropDatabase' => 1]);
    }
}
