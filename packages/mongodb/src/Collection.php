<?php

declare(strict_types=1);

namespace Renesans\MongoDb;

use Renesans\MongoDb\Bson\Encoder;
use Renesans\MongoDb\Bson\ObjectId;
use Renesans\MongoDb\Exception\CommandException;
use Renesans\MongoDb\Exception\MongoException;

final class Collection
{
    private const MAX_BATCH_DOCUMENTS = 1000;

    private const MAX_BATCH_BYTES = 12_000_000;
    public function __construct(
        private readonly MongoClient $client,
        private readonly string $database,
        private readonly string $name,
    ) {
        if ($name === '') {
            throw new \InvalidArgumentException('MongoDB collection name must not be empty');
        }
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * @param array<string, mixed> $document
     */
    public function insertOne(array $document): ObjectId|string
    {
        $ids = $this->insert([$document]);

        return $ids[0];
    }

    /**
     * @param list<array<string, mixed>> $documents
     * @return list<ObjectId|string>
     */
    public function insertMany(array $documents): array
    {
        if ($documents === []) {
            return [];
        }

        return $this->insert($documents);
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $options
     */
    public function find(array $filter = [], array $options = []): Cursor
    {
        $command = [
            'find' => $this->name,
            'filter' => $filter === [] ? new \stdClass() : $filter,
        ];

        if (isset($options['projection']) && \is_array($options['projection'])) {
            $command['projection'] = $options['projection'];
        }

        if (isset($options['sort']) && \is_array($options['sort'])) {
            $command['sort'] = $options['sort'];
        }

        if (isset($options['skip'])) {
            $command['skip'] = (int) $options['skip'];
        }

        if (isset($options['limit'])) {
            $command['limit'] = (int) $options['limit'];
        }

        $batchSize = null;

        if (isset($options['batchSize'])) {
            $batchSize = (int) $options['batchSize'];
            $command['batchSize'] = $batchSize;
        }

        $response = $this->client->command($this->database, $command);

        return $this->createCursor($response, $batchSize);
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $options
     * @return array<string, mixed>|null
     */
    public function findOne(array $filter = [], array $options = []): ?array
    {
        $options['limit'] = 1;
        $cursor = $this->find($filter, $options);
        $documents = $cursor->toArray();

        return $documents[0] ?? null;
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $update
     * @param array<string, mixed> $options
     */
    public function updateOne(array $filter, array $update, array $options = []): UpdateResult
    {
        return $this->update($filter, $update, false, $options);
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $update
     * @param array<string, mixed> $options
     */
    public function updateMany(array $filter, array $update, array $options = []): UpdateResult
    {
        return $this->update($filter, $update, true, $options);
    }

    /**
     * @param array<string, mixed> $filter
     */
    public function deleteOne(array $filter): DeleteResult
    {
        return $this->delete($filter, false);
    }

    /**
     * @param array<string, mixed> $filter
     */
    public function deleteMany(array $filter): DeleteResult
    {
        return $this->delete($filter, true);
    }

    /**
     * @param array<string, mixed> $filter
     */
    public function countDocuments(array $filter = []): int
    {
        $response = $this->client->command($this->database, [
            'count' => $this->name,
            'query' => $filter === [] ? new \stdClass() : $filter,
        ]);

        $count = $response['n'] ?? 0;

        return \is_int($count) ? $count : (int) $count;
    }

    /**
     * @param array<array-key, mixed> $pipeline
     */
    public function aggregate(array $pipeline): Cursor
    {
        if (!\array_is_list($pipeline)) {
            throw new \InvalidArgumentException('Aggregation pipeline must be a list of stages');
        }

        if ($pipeline === []) {
            return new Cursor($this->client, $this->database, $this->name, [], 0);
        }

        $response = $this->client->command($this->database, [
            'aggregate' => $this->name,
            'pipeline' => $pipeline,
            'cursor' => new \stdClass(),
        ]);

        return $this->createCursor($response, null);
    }

    /**
     * @param array<string, int|float|string> $keys
     * @param array<string, mixed> $options
     */
    public function createIndex(array $keys, array $options = []): string
    {
        if ($keys === []) {
            throw new \InvalidArgumentException('Index keys must not be empty');
        }

        $name = isset($options['name']) && \is_string($options['name']) && $options['name'] !== ''
            ? $options['name']
            : $this->defaultIndexName($keys);

        $index = [
            'key' => $keys,
            'name' => $name,
        ];

        foreach ($options as $option => $value) {
            if ($option === 'name') {
                continue;
            }

            $index[$option] = $value;
        }

        $this->client->command($this->database, [
            'createIndexes' => $this->name,
            'indexes' => [$index],
        ]);

        return $name;
    }

    public function drop(): void
    {
        try {
            $this->client->command($this->database, ['drop' => $this->name]);
        } catch (CommandException $error) {
            if ($error->getCode() === 26) {
                return;
            }

            throw $error;
        }
    }

    /**
     * @param list<array<string, mixed>> $documents
     * @return list<ObjectId|string>
     */
    private function insert(array $documents): array
    {
        $prepared = [];
        $ids = [];

        foreach ($documents as $document) {
            if (!\array_key_exists('_id', $document)) {
                $document = ['_id' => ObjectId::generate()] + $document;
            }

            $id = $document['_id'];

            if ($id instanceof ObjectId || \is_string($id)) {
                $ids[] = $id;
            } elseif (\is_int($id) || \is_float($id)) {
                $ids[] = (string) $id;
            } else {
                throw new MongoException('Unsupported _id type: ' . \get_debug_type($id));
            }

            $prepared[] = $document;
        }

        $batch = [];
        $batchBytes = 0;

        foreach ($prepared as $document) {
            $documentBytes = \strlen(Encoder::encodeDocument($document));

            if ($documentBytes > self::MAX_BATCH_BYTES) {
                throw new MongoException('MongoDB document exceeds maximum insert batch size');
            }

            if ($batch !== [] && (count($batch) >= self::MAX_BATCH_DOCUMENTS || $batchBytes + $documentBytes > self::MAX_BATCH_BYTES)) {
                $this->client->command($this->database, [
                    'insert' => $this->name,
                    'documents' => $batch,
                    'ordered' => true,
                ]);
                $batch = [];
                $batchBytes = 0;
            }

            $batch[] = $document;
            $batchBytes += $documentBytes;
        }

        if ($batch !== []) {
            $this->client->command($this->database, [
                'insert' => $this->name,
                'documents' => $batch,
                'ordered' => true,
            ]);
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $update
     * @param array<string, mixed> $options
     */
    private function update(array $filter, array $update, bool $multi, array $options): UpdateResult
    {
        if ($update === []) {
            throw new \InvalidArgumentException('Update document must not be empty');
        }

        $statement = [
            'q' => $filter === [] ? new \stdClass() : $filter,
            'u' => $update,
            'multi' => $multi,
            'upsert' => (bool) ($options['upsert'] ?? false),
        ];

        if (isset($options['arrayFilters']) && \is_array($options['arrayFilters'])) {
            $statement['arrayFilters'] = $options['arrayFilters'];
        }

        if (isset($options['collation']) && \is_array($options['collation'])) {
            $statement['collation'] = $options['collation'];
        }

        $response = $this->client->command($this->database, [
            'update' => $this->name,
            'updates' => [$statement],
            'ordered' => true,
        ]);

        $matched = $response['n'] ?? 0;
        $modified = $response['nModified'] ?? 0;
        $matchedCount = \is_int($matched) ? $matched : (int) $matched;
        $modifiedCount = \is_int($modified) ? $modified : (int) $modified;
        $upsertedId = null;

        if (isset($response['upserted']) && \is_array($response['upserted']) && $response['upserted'] !== []) {
            $entry = $response['upserted'][0] ?? null;

            if (\is_array($entry) && \array_key_exists('_id', $entry)) {
                $candidate = $entry['_id'];

                if ($candidate instanceof ObjectId || \is_string($candidate) || \is_int($candidate)) {
                    $upsertedId = $candidate;
                }
            }

            $matchedCount = \max(0, $matchedCount - \count($response['upserted']));
        }

        return new UpdateResult($matchedCount, $modifiedCount, $upsertedId);
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function delete(array $filter, bool $multi): DeleteResult
    {
        $response = $this->client->command($this->database, [
            'delete' => $this->name,
            'deletes' => [[
                'q' => $filter === [] ? new \stdClass() : $filter,
                'limit' => $multi ? 0 : 1,
            ]],
            'ordered' => true,
        ]);

        $deleted = $response['n'] ?? 0;

        return new DeleteResult(\is_int($deleted) ? $deleted : (int) $deleted);
    }

    /**
     * @param array<string, mixed> $response
     */
    private function createCursor(array $response, ?int $batchSize): Cursor
    {
        $cursor = $response['cursor'] ?? null;

        if (!\is_array($cursor)) {
            throw new MongoException('Invalid command response: missing cursor document');
        }

        $firstBatch = $cursor['firstBatch'] ?? [];
        $cursorId = $cursor['id'] ?? 0;

        if (!\is_array($firstBatch) || !\is_int($cursorId)) {
            throw new MongoException('Invalid cursor document in response');
        }

        $documents = [];

        foreach ($firstBatch as $document) {
            if (\is_array($document)) {
                $documents[] = $document;
            }
        }

        return new Cursor($this->client, $this->database, $this->name, $documents, $cursorId, $batchSize);
    }

    /**
     * @param array<string, int|float|string> $keys
     */
    private function defaultIndexName(array $keys): string
    {
        $parts = [];

        foreach ($keys as $field => $direction) {
            $parts[] = $field . '_' . (string) $direction;
        }

        return \implode('_', $parts);
    }
}
