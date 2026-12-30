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
use WeakMap;
use WeakReference;

final class DocumentManager
{
    private const IDENTITY_MAP_MIN_PRUNE = 64;

    private readonly MetadataFactory $factory;

    private readonly DocumentMapper $mapper;

    private readonly Database $database;

    /** @var array<string, WeakReference<object>> */
    private array $identity = [];

    private int $identityPruneThreshold = self::IDENTITY_MAP_MIN_PRUNE;

    /** @var \WeakMap<object, string> */
    private \WeakMap $documentKeys;

    /** @var \WeakMap<object, ManagedState> */
    private \WeakMap $states;

    /** @var array<int, object> */
    private array $pendingDocuments = [];

    /** @var array<string, ReflectionClass<object>> */
    private array $reflections = [];

    /** @var array<string, string> */
    private array $identityPrefixes = [];

    /** @var array<string, Collection> */
    private array $collections = [];

    /** @var array<string, array{ids: array<string, mixed>, slots: list<array{document: object, metadata: ClassMetadata, property: string, many: bool, keys: list<string>}>}> */
    private array $pendingReferences = [];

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
        $this->documentKeys = new WeakMap();
        $this->states = new WeakMap();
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
        $existing = $identityKey !== null ? $this->lookupIdentity($identityKey) : null;

        if ($existing !== null) {
            return $existing;
        }

        $raw = $this->collection($metadata)->findOne(['_id' => $queryId]);

        if ($raw === null) {
            return null;
        }

        $documents = $this->hydrateMany($metadata, [$raw]);

        return $documents[0] ?? null;
    }

    /**
     * @return list<object>
     */
    public function findAll(string $class): array
    {
        $metadata = $this->factory->getMetadata($class);
        $cursor = $this->collection($metadata)->find([], []);

        return $this->hydrateMany($metadata, $cursor->toArray());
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

        return $this->hydrateMany($metadata, $cursor->toArray());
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

        $documents = $this->hydrateMany($metadata, [$raw]);

        return $documents[0] ?? null;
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
        $state = $this->states[$document] ?? null;

        if ($state !== null) {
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
        $id = $this->mapper->readProperty($document, $metadata, $metadata->idProperty);
        $this->states[$document] = new ManagedState(
            $document,
            $metadata,
            true,
            false,
            [],
            $id['initialized'] ? $id['value'] : null,
        );
        $this->pendingDocuments[\spl_object_id($document)] = $document;
    }

    public function remove(object $document): void
    {
        $metadata = $this->factory->getMetadata($document::class);
        $state = $this->states[$document] ?? null;

        if ($state !== null) {
            $state->removed = true;
            $this->pendingDocuments[\spl_object_id($document)] = $document;
            $this->unregisterDocument($document);

            return;
        }

        $id = $this->mapper->readProperty($document, $metadata, $metadata->idProperty);
        $isNew = !$id['initialized'] || $id['value'] === null;
        $this->states[$document] = new ManagedState(
            $document,
            $metadata,
            $isNew,
            true,
            [],
            $id['initialized'] ? $id['value'] : null,
        );
        $this->pendingDocuments[\spl_object_id($document)] = $document;
    }

    public function flush(): void
    {
        $documents = [];

        foreach ($this->states as $document => $state) {
            $documents[] = $document;
        }

        foreach ($documents as $document) {
            $state = $this->states[$document] ?? null;

            if ($state === null) {
                continue;
            }

            if ($state->removed) {
                $this->flushRemoval($state);
                unset($this->states[$document], $this->pendingDocuments[\spl_object_id($document)]);
                continue;
            }

            if ($state->isNew) {
                $this->flushInsert($state);
                unset($this->pendingDocuments[\spl_object_id($document)]);
                continue;
            }

            $this->flushUpdate($state);
        }
    }

    public function clear(): void
    {
        $this->identity = [];
        $this->identityPruneThreshold = self::IDENTITY_MAP_MIN_PRUNE;
        $this->documentKeys = new WeakMap();
        $this->states = new WeakMap();
        $this->pendingDocuments = [];
        $this->pendingReferences = [];
    }

    public function contains(object $document): bool
    {
        $state = $this->states[$document] ?? null;

        return $state !== null && !$state->removed;
    }

    public function getRepository(string $class): DocumentRepository
    {
        $this->factory->getMetadata($class);

        return new DocumentRepository($this, $class);
    }

    private function flushRemoval(ManagedState $state): void
    {
        $document = $state->document();

        if ($document === null) {
            return;
        }

        if (!$state->isNew) {
            $id = $this->mapper->readProperty(
                $document,
                $state->metadata,
                $state->metadata->idProperty,
            );

            if ($id['initialized'] && $id['value'] !== null) {
                $queryId = $this->mapper->normalizeIdForQuery($state->metadata, $id['value']);
                $this->collection($state->metadata)->deleteOne(['_id' => $queryId]);
            }
        }

        $this->unregisterDocument($document);
    }

    private function flushInsert(ManagedState $state): void
    {
        $document = $state->document();

        if ($document === null) {
            return;
        }

        $data = $this->mapper->extract($document, $state->metadata, true);
        $this->collection($state->metadata)->insertOne($data);
        $state->isNew = false;

        $id = $this->mapper->readProperty(
            $document,
            $state->metadata,
            $state->metadata->idProperty,
        );

        if ($id['initialized'] && $id['value'] !== null) {
            $this->registerIdentity($state->metadata, $document, $id['value']);
            $state->originalId = $id['value'];
        } elseif (isset($data['_id'])) {
            $this->registerIdentity($state->metadata, $document, $data['_id']);
            $state->originalId = $data['_id'];
        }

        $state->snapshot = $this->mapper->snapshot($data);
    }

    private function flushUpdate(ManagedState $state): void
    {
        $document = $state->document();

        if ($document === null) {
            return;
        }

        $data = $this->mapper->extract($document, $state->metadata, false);
        $id = $data['_id'] ?? null;

        if ($id === null) {
            throw new OdmException(
                'Cannot update document "' . $state->metadata->entityClass . '" without an identifier',
            );
        }

        $currentIdCanonical = $this->mapper->canonicalId($this->mapper->convertIdForProperty($state->metadata, $id));

        if ($state->originalId !== null) {
            $originalCanonical = $this->mapper->canonicalId(
                $this->mapper->convertIdForProperty($state->metadata, $state->originalId),
            );

            if ($originalCanonical !== null && $currentIdCanonical !== $originalCanonical) {
                throw new OdmException(
                    'Cannot change identifier of managed document "' . $state->metadata->entityClass . '"',
                );
            }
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
        $result = $this->collection($state->metadata)->updateOne(['_id' => $queryId], ['$set' => $changes]);

        if ($result->matchedCount === 0) {
            throw new OdmException(
                'Managed document "' . $state->metadata->entityClass . '" was not found during update',
            );
        }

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
     * @param list<array<string, mixed>> $rawDocuments
     * @return list<object>
     */
    private function hydrateMany(ClassMetadata $metadata, array $rawDocuments): array
    {
        if ($rawDocuments === []) {
            return [];
        }

        $this->pendingReferences = [];
        $documents = [];

        try {
            foreach ($rawDocuments as $raw) {
                $documents[] = $this->hydrateRaw($metadata, $raw);
            }

            $this->flushPendingReferences();
        } catch (\Throwable $exception) {
            $this->pendingReferences = [];

            throw $exception;
        }

        return $documents;
    }

    /**
     * @param array<string, mixed> $raw
     */
    private function hydrateRaw(ClassMetadata $metadata, array $raw): object
    {
        $rawId = $raw['_id'] ?? null;
        $identityKey = $rawId !== null
            ? $this->identityKey($metadata, $this->mapper->convertIdForProperty($metadata, $rawId))
            : null;

        if ($identityKey !== null) {
            $existing = $this->lookupIdentity($identityKey);

            if ($existing !== null) {
                return $existing;
            }
        }

        $reflection = $this->reflections[$metadata->entityClass]
            ??= new ReflectionClass($metadata->entityClass);
        $document = $reflection->newInstanceWithoutConstructor();
        $idValue = $rawId !== null ? $this->mapper->convertIdForProperty($metadata, $rawId) : null;

        if ($identityKey !== null) {
            $this->registerIdentity($metadata, $document, $idValue);
        }

        try {
            $this->mapper->hydrateFields($document, $metadata, $raw);
            $snapshotSource = [];

            foreach ($metadata->fieldMap as $fieldName) {
                if (array_key_exists($fieldName, $raw)) {
                    $snapshotSource[$fieldName] = $raw[$fieldName];
                }
            }

            foreach ($metadata->referenceMap as $reference) {
                if (array_key_exists($reference->name, $raw)) {
                    $snapshotSource[$reference->name] = $raw[$reference->name];
                }
            }

            $state = new ManagedState(
                $document,
                $metadata,
                false,
                false,
                $this->mapper->snapshot($snapshotSource),
                $idValue,
            );
            $this->states[$document] = $state;
            $this->queueDocumentReferences($document, $metadata, $raw);
        } catch (\Throwable $exception) {
            if ($identityKey !== null) {
                $existing = $this->lookupIdentity($identityKey);

                if ($existing === $document) {
                    unset($this->identity[$identityKey]);
                }

                unset($this->documentKeys[$document]);
            }

            $state = $this->states[$document] ?? null;

            if ($state !== null && $state->document() === $document) {
                unset($this->states[$document]);
            }

            throw $exception;
        }

        return $document;
    }

    /**
     * @param array<string, mixed> $raw
     */
    private function queueDocumentReferences(object $document, ClassMetadata $metadata, array $raw): void
    {
        foreach ($metadata->referenceMap as $property => $reference) {
            if (!array_key_exists($reference->name, $raw)) {
                continue;
            }

            $value = $raw[$reference->name];
            $targetMetadata = $this->factory->getMetadata($reference->targetClass);
            $this->pendingReferences[$reference->targetClass] ??= ['ids' => [], 'slots' => []];

            if ($reference->many) {
                if ($value instanceof \Traversable) {
                    $value = iterator_to_array($value, false);
                }

                if ($value === null) {
                    $value = [];
                } elseif (!is_array($value)) {
                    $value = [$value];
                }

                $keys = [];

                foreach ($value as $relatedId) {
                    if ($relatedId === null) {
                        continue;
                    }

                    $queryId = $this->mapper->normalizeIdForQuery($targetMetadata, $relatedId);

                    if (!($queryId instanceof ObjectId) && !is_string($queryId) && !is_int($queryId)) {
                        continue;
                    }

                    $key = $this->mapper->canonicalId($queryId);

                    if ($key === null) {
                        continue;
                    }

                    $this->pendingReferences[$reference->targetClass]['ids'][$key] = $queryId;
                    $keys[] = $key;
                }

                $this->pendingReferences[$reference->targetClass]['slots'][] = [
                    'document' => $document,
                    'metadata' => $metadata,
                    'property' => $property,
                    'many' => true,
                    'keys' => $keys,
                ];
                continue;
            }

            if ($value === null) {
                $this->mapper->setProperty($document, $metadata, $property, null);
                continue;
            }

            $queryId = $this->mapper->normalizeIdForQuery($targetMetadata, $value);

            if (!($queryId instanceof ObjectId) && !is_string($queryId) && !is_int($queryId)) {
                $this->mapper->setProperty($document, $metadata, $property, null);
                continue;
            }

            $key = $this->mapper->canonicalId($queryId);

            if ($key === null) {
                $this->mapper->setProperty($document, $metadata, $property, null);
                continue;
            }

            $targetIdentityKey = $this->identityKey($targetMetadata, $queryId);
            $existing = $targetIdentityKey !== null ? $this->lookupIdentity($targetIdentityKey) : null;

            if ($existing !== null) {
                $this->mapper->setProperty($document, $metadata, $property, $existing);
                continue;
            }

            $this->pendingReferences[$reference->targetClass]['ids'][$key] = $queryId;
            $this->pendingReferences[$reference->targetClass]['slots'][] = [
                'document' => $document,
                'metadata' => $metadata,
                'property' => $property,
                'many' => false,
                'keys' => [$key],
            ];
        }
    }

    private function flushPendingReferences(): void
    {
        while ($this->pendingReferences !== []) {
            $groups = $this->pendingReferences;
            $this->pendingReferences = [];

            foreach ($groups as $targetClass => $group) {
                $this->resolveReferenceGroup($targetClass, $group);
            }
        }
    }

    /**
     * @param array{ids: array<string, mixed>, slots: list<array{document: object, metadata: ClassMetadata, property: string, many: bool, keys: list<string>}>} $group
     */
    private function resolveReferenceGroup(string $targetClass, array $group): void
    {
        $targetMetadata = $this->factory->getMetadata($targetClass);
        $resolved = [];

        if ($group['ids'] !== []) {
            $cursor = $this->collection($targetMetadata)->find(['_id' => ['$in' => array_values($group['ids'])]]);
            $rawDocuments = $cursor->toArray();

            foreach ($rawDocuments as $raw) {
                $document = $this->hydrateRaw($targetMetadata, $raw);
                $rawId = $raw['_id'] ?? null;

                if ($rawId === null) {
                    continue;
                }

                $converted = $this->mapper->convertIdForProperty($targetMetadata, $rawId);
                $key = $this->mapper->canonicalId($converted);

                if ($key !== null) {
                    $resolved[$key] = $document;
                }
            }
        }

        foreach ($group['slots'] as $slot) {
            $document = $slot['document'];

            if (!isset($this->states[$document])) {
                continue;
            }

            if ($slot['many']) {
                $related = [];

                foreach ($slot['keys'] as $key) {
                    if (isset($resolved[$key])) {
                        $related[] = $resolved[$key];
                    }
                }

                $this->mapper->setProperty($document, $slot['metadata'], $slot['property'], $related);
                continue;
            }

            $key = $slot['keys'][0] ?? null;
            $related = $key !== null ? ($resolved[$key] ?? null) : null;
            $this->mapper->setProperty($document, $slot['metadata'], $slot['property'], $related);
        }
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

    private function lookupIdentity(string $key): ?object
    {
        $reference = $this->identity[$key] ?? null;

        if ($reference === null) {
            return null;
        }

        $document = $reference->get();

        if ($document === null) {
            unset($this->identity[$key]);

            return null;
        }

        return $document;
    }

    private function registerIdentity(ClassMetadata $metadata, object $document, mixed $id): void
    {
        $key = $this->identityKey($metadata, $id);

        if ($key === null) {
            return;
        }

        $this->identity[$key] = WeakReference::create($document);
        $this->documentKeys[$document] = $key;
        $this->pruneIdentityIfNeeded();
    }

    private function pruneIdentityIfNeeded(): void
    {
        if (count($this->identity) < $this->identityPruneThreshold) {
            return;
        }

        $alive = 0;

        foreach ($this->identity as $key => $reference) {
            $document = $reference->get();

            if ($document === null || !isset($this->states[$document])) {
                unset($this->identity[$key]);
                continue;
            }

            $alive++;
        }

        $this->identityPruneThreshold = max(self::IDENTITY_MAP_MIN_PRUNE, $alive * 2);
    }

    private function unregisterDocument(object $document): void
    {
        if (!isset($this->documentKeys[$document])) {
            return;
        }

        $key = $this->documentKeys[$document];
        $reference = $this->identity[$key] ?? null;

        if ($reference !== null && $reference->get() === $document) {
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
