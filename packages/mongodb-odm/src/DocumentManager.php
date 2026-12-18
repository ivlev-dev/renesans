<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm;

use ReflectionClass;
use Renesans\MongoDb\Bson\ObjectId;
use Renesans\MongoDb\Collection;
use Renesans\MongoDb\Database;
use Renesans\MongoDb\MongoClient;
use Renesans\MongoDb\Odm\Exception\OdmException;
use Renesans\MongoDb\Odm\Internal\DocumentMapper;
use Renesans\MongoDb\Odm\Internal\ManagedState;

final class DocumentManager
{
    private readonly MetadataFactory $factory;

    private readonly DocumentMapper $mapper;

    private readonly Database $database;

    /** @var array<string, object> */
    private array $identity = [];

    /** @var \WeakMap<object, string> */
    private \WeakMap $documentKeys;

    /** @var array<int, ManagedState> */
    private array $states = [];

    /** @var array<string, ReflectionClass<object>> */
    private array $reflections = [];

    /** @var array<string, string> */
    private array $identityPrefixes = [];

    /** @var array<string, Collection> */
    private array $collections = [];

    public function __construct(
        private readonly MongoClient $client,
        private readonly string $databaseName,
        ?MetadataFactory $factory = null,
    ) {
        if ($databaseName === '') {
            throw new OdmException('Database name must not be empty');
        }

        $this->factory = $factory ?? new MetadataFactory();
        $this->mapper = new DocumentMapper($this->factory);
        $this->database = $client->selectDatabase($databaseName);
        $this->documentKeys = new \WeakMap();
    }

    public function getClient(): MongoClient
    {
        return $this->client;
    }

    public function getDatabaseName(): string
    {
        return $this->databaseName;
    }

    public function getMetadata(string $class): ClassMetadata
    {
        return $this->factory->getMetadata($class);
    }

    public function find(string $class, mixed $id): ?object
    {
        $metadata = $this->factory->getMetadata($class);

        if ($id === null) {
            return null;
        }

        $queryId = is_string($id) && $metadata->idIsString
            ? $id
            : $this->mapper->normalizeIdForQuery($metadata, $id);
        $identityKey = $this->identityKey($metadata, $queryId);
        if ($identityKey !== null && isset($this->identity[$identityKey])) {
            return $this->identity[$identityKey];
        }

        $raw = $this->collection($metadata)->findOne(['_id' => $queryId]);
        if ($raw === null) {
            return null;
        }

        return $this->hydrate($metadata, $raw);
    }

    /**
     * @return list<object>
     */
    public function findAll(string $class): array
    {
        $metadata = $this->factory->getMetadata($class);
        $cursor = $this->collection($metadata)->find([], []);
        $documents = [];

        foreach ($cursor->toArray() as $raw) {
            $documents[] = $this->hydrate($metadata, $raw);
        }

        return $documents;
    }

    /**
     * @param array<string, mixed> $criteria
     * @param array<string, mixed> $sort
     * @return list<object>
     */
    public function findBy(
        string $class,
        array $criteria = [],
        ?int $limit = null,
        ?int $offset = null,
        array $sort = [],
    ): array {
        $metadata = $this->factory->getMetadata($class);
        $filter = $this->mapper->mapCriteria($metadata, $criteria);
        $options = [];

        if ($limit !== null) {
            $options['limit'] = $limit;
        }

        if ($offset !== null) {
            $options['skip'] = $offset;
        }

        if ($sort !== []) {
            $options['sort'] = $this->mapper->mapSort($metadata, $sort);
        }

        $cursor = $this->collection($metadata)->find($filter, $options);
        $documents = [];

        foreach ($cursor->toArray() as $raw) {
            $documents[] = $this->hydrate($metadata, $raw);
        }

        return $documents;
    }

    /**
     * @param array<string, mixed> $criteria
     */
    public function findOneBy(string $class, array $criteria): ?object
    {
        $metadata = $this->factory->getMetadata($class);
        $filter = $this->mapper->mapCriteria($metadata, $criteria);
        $raw = $this->collection($metadata)->findOne($filter);

        if ($raw === null) {
            return null;
        }

        return $this->hydrate($metadata, $raw);
    }

    /**
     * @param array<string, mixed> $criteria
     */
    public function count(string $class, array $criteria = []): int
    {
        $metadata = $this->factory->getMetadata($class);
        $filter = $this->mapper->mapCriteria($metadata, $criteria);

        return $this->collection($metadata)->countDocuments($filter);
    }

    public function persist(object $document): void
    {
        $metadata = $this->factory->getMetadata($document::class);
        $objectId = spl_object_id($document);

        if (isset($this->states[$objectId]) && $this->states[$objectId]->document === $document) {
            $state = $this->states[$objectId];
            if ($state->removed) {
                $state->removed = false;
                if (!$state->isNew) {
                    $id = $this->mapper->readProperty($document, $metadata, $metadata->idProperty);
                    if ($id['initialized'] && $id['value'] !== null) {
                        $this->registerIdentity($metadata, $document, $id['value']);
                    }
                }
            }

            return;
        }

        $this->mapper->ensureId($document, $metadata);
        $this->states[$objectId] = new ManagedState($document, $metadata, true, false, []);
    }

    public function remove(object $document): void
    {
        $metadata = $this->factory->getMetadata($document::class);
        $objectId = spl_object_id($document);

        if (isset($this->states[$objectId]) && $this->states[$objectId]->document === $document) {
            $this->states[$objectId]->removed = true;
            $this->unregisterDocument($document);

            return;
        }

        $id = $this->mapper->readProperty($document, $metadata, $metadata->idProperty);
        $isNew = !$id['initialized'] || $id['value'] === null;
        $this->states[$objectId] = new ManagedState($document, $metadata, $isNew, true, []);
    }

    public function flush(): void
    {
        foreach (array_keys($this->states) as $objectId) {
            $state = $this->states[$objectId];

            if ($state->removed) {
                $this->flushRemoval($state);
                unset($this->states[$objectId]);
                continue;
            }

            if ($state->isNew) {
                $this->flushInsert($state);
                continue;
            }

            $this->flushUpdate($state);
        }
    }

    public function clear(): void
    {
        $this->identity = [];
        $this->documentKeys = new \WeakMap();
        $this->states = [];
    }

    public function contains(object $document): bool
    {
        $objectId = spl_object_id($document);

        return isset($this->states[$objectId])
            && $this->states[$objectId]->document === $document
            && !$this->states[$objectId]->removed;
    }

    public function getRepository(string $class): DocumentRepository
    {
        $this->factory->getMetadata($class);

        return new DocumentRepository($this, $class);
    }

    private function flushRemoval(ManagedState $state): void
    {
        if (!$state->isNew) {
            $id = $this->mapper->readProperty(
                $state->document,
                $state->metadata,
                $state->metadata->idProperty,
            );

            if ($id['initialized'] && $id['value'] !== null) {
                $queryId = $this->mapper->normalizeIdForQuery($state->metadata, $id['value']);
                $this->collection($state->metadata)->deleteOne(['_id' => $queryId]);
            }
        }

        $this->unregisterDocument($state->document);
    }

    private function flushInsert(ManagedState $state): void
    {
        $data = $this->mapper->extract($state->document, $state->metadata, true);
        $this->collection($state->metadata)->insertOne($data);
        $state->isNew = false;

        $id = $this->mapper->readProperty(
            $state->document,
            $state->metadata,
            $state->metadata->idProperty,
        );

        if ($id['initialized'] && $id['value'] !== null) {
            $this->registerIdentity($state->metadata, $state->document, $id['value']);
        } elseif (isset($data['_id'])) {
            $this->registerIdentity($state->metadata, $state->document, $data['_id']);
        }

        $state->snapshot = $this->mapper->snapshot($data);
    }

    private function flushUpdate(ManagedState $state): void
    {
        $data = $this->mapper->extract($state->document, $state->metadata, false);
        $id = $data['_id'] ?? null;

        if ($id === null) {
            throw new OdmException(
                'Cannot update document "' . $state->metadata->entityClass . '" without an identifier',
            );
        }

        $changes = [];
        $canonicals = [];
        $snapshot = $state->snapshot;
        $allPresent = true;
        $fieldCount = 0;

        foreach ($data as $field => $value) {
            if ($field === '_id') {
                continue;
            }

            $fieldCount++;
            $exists = array_key_exists($field, $snapshot);

            if (!$exists) {
                $allPresent = false;
            }

            $canonical = $this->mapper->canonicalize($value);

            if (!$exists || $snapshot[$field] !== $canonical) {
                $changes[$field] = $value;
                $canonicals[$field] = $canonical;
            }
        }

        if ($changes === []) {
            return;
        }

        $queryId = $this->mapper->normalizeIdForQuery($state->metadata, $id);
        $this->collection($state->metadata)->updateOne(['_id' => $queryId], ['$set' => $changes]);

        if ($allPresent && $fieldCount === count($snapshot)) {
            foreach ($canonicals as $field => $canonical) {
                $snapshot[$field] = $canonical;
            }

            $state->snapshot = $snapshot;

            return;
        }

        $state->snapshot = $this->mapper->snapshot($data);
    }

    /**
     * @param array<string, mixed> $raw
     */
    private function hydrate(ClassMetadata $metadata, array $raw): object
    {
        $rawId = $raw['_id'] ?? null;
        $identityKey = $rawId !== null
            ? $this->identityKey($metadata, $this->mapper->convertIdForProperty($metadata, $rawId))
            : null;

        if ($identityKey !== null && isset($this->identity[$identityKey])) {
            return $this->identity[$identityKey];
        }

        $reflection = $this->reflections[$metadata->entityClass]
            ??= new ReflectionClass($metadata->entityClass);
        $document = $reflection->newInstanceWithoutConstructor();

        if ($identityKey !== null) {
            $this->identity[$identityKey] = $document;
            $this->documentKeys[$document] = $identityKey;
        }

        try {
            $this->mapper->hydrateFields($document, $metadata, $raw);

            foreach ($metadata->referenceMap as $property => $reference) {
                if (!array_key_exists($reference->name, $raw)) {
                    continue;
                }

                $value = $raw[$reference->name];

                if ($reference->many) {
                    if ($value instanceof \Traversable) {
                        $value = iterator_to_array($value, false);
                    }

                    if ($value === null) {
                        $value = [];
                    } elseif (!is_array($value)) {
                        $value = [$value];
                    }

                    $related = [];
                    foreach ($value as $relatedId) {
                        $resolved = $this->resolveReference($reference, $relatedId);
                        if ($resolved !== null) {
                            $related[] = $resolved;
                        }
                    }

                    $this->mapper->setProperty($document, $metadata, $property, $related);
                    continue;
                }

                $resolved = $value === null ? null : $this->resolveReference($reference, $value);
                $this->mapper->setProperty($document, $metadata, $property, $resolved);
            }

            $snapshotData = $this->mapper->extract($document, $metadata, false);
            $state = new ManagedState($document, $metadata, false, false, $this->mapper->snapshot($snapshotData));
            $this->states[spl_object_id($document)] = $state;
        } catch (\Throwable $exception) {
            if ($identityKey !== null) {
                if (($this->identity[$identityKey] ?? null) === $document) {
                    unset($this->identity[$identityKey]);
                }
                unset($this->documentKeys[$document]);
            }

            throw $exception;
        }

        return $document;
    }

    private function resolveReference(ReferenceMetadata $reference, mixed $id): ?object
    {
        if ($id === null) {
            return null;
        }

        if ($id instanceof ObjectId || is_string($id) || is_int($id)) {
            return $this->find($reference->targetClass, $id);
        }

        return null;
    }

    private function identityKey(ClassMetadata $metadata, mixed $id): ?string
    {
        if (is_string($id)) {
            $prefix = $this->identityPrefixes[$metadata->entityClass]
                ??= strtolower($metadata->entityClass) . ':';

            return $prefix . $id;
        }

        $canonical = $this->mapper->canonicalId($id);
        if ($canonical === null) {
            return null;
        }

        $prefix = $this->identityPrefixes[$metadata->entityClass]
            ??= strtolower($metadata->entityClass) . ':';

        return $prefix . $canonical;
    }

    private function registerIdentity(ClassMetadata $metadata, object $document, mixed $id): void
    {
        $key = $this->identityKey($metadata, $id);
        if ($key === null) {
            return;
        }

        $this->identity[$key] = $document;
        $this->documentKeys[$document] = $key;
    }

    private function unregisterDocument(object $document): void
    {
        if (!isset($this->documentKeys[$document])) {
            return;
        }

        $key = $this->documentKeys[$document];
        if (($this->identity[$key] ?? null) === $document) {
            unset($this->identity[$key]);
        }

        unset($this->documentKeys[$document]);
    }

    private function collection(ClassMetadata $metadata): Collection
    {
        return $this->collections[$metadata->collection]
            ??= $this->database->collection($metadata->collection);
    }
}
