<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

use Renesans\Orm\EntityManager;
use Renesans\Orm\Metadata\ClassMetadata;
use WeakReference;

/**
 * Batches eager and final-target to-one association loads.
 *
 * @internal
 */
final class EagerToOneLoader
{
    private const QUERY_CHUNK_SIZE = 500;

    /** @var array<string, array{metadata: ClassMetadata, entries: array<string, array{owner: WeakReference<object>, property: string, id: mixed}>}> */
    private array $pending = [];

    /** @var array<string, true> */
    private array $deferredGroups = [];

    private readonly EntityManager $entityManager;

    private readonly Hydrator $hydrator;

    public function __construct(EntityManager $entityManager, Hydrator $hydrator)
    {
        $this->entityManager = $entityManager;
        $this->hydrator = $hydrator;
    }

    public function clear(): void
    {
        $this->pending = [];
        $this->deferredGroups = [];
    }

    public function hasDeferredGroups(): bool
    {
        return $this->deferredGroups !== [];
    }

    /**
     * @return list<string>
     */
    public function takeDeferredGroupKeys(): array
    {
        $keys = array_keys($this->deferredGroups);
        $this->deferredGroups = [];

        return $keys;
    }

    public function hasPendingGroup(string $groupKey): bool
    {
        return isset($this->pending[$groupKey]);
    }

    public function defer(ClassMetadata $targetMetadata, object $owner, string $propertyName, mixed $idValue): void
    {
        $groupKey = strtolower($targetMetadata->className);

        if (!isset($this->pending[$groupKey])) {
            $this->pending[$groupKey] = [
                'metadata' => $targetMetadata,
                'entries' => [],
            ];
        }

        $entryKey = spl_object_id($owner) . "\0" . $propertyName;
        $this->pending[$groupKey]['entries'][$entryKey] = [
            'owner' => WeakReference::create($owner),
            'property' => $propertyName,
            'id' => $idValue,
        ];
        $this->deferredGroups[$groupKey] = true;
    }

    public function flushGroup(string $groupKey): void
    {
        $batch = $this->pending[$groupKey] ?? null;

        if ($batch === null) {
            return;
        }

        unset($this->pending[$groupKey]);
        $metadata = $batch['metadata'];
        $entries = $batch['entries'];

        if ($entries === []) {
            return;
        }

        $this->hydrator->withHydrationBatch(function () use ($metadata, $entries): void {
            $this->hydrateGroup($metadata, $entries);
        });
    }

    /**
     * @param array<string, array{owner: WeakReference<object>, property: string, id: mixed}> $entries
     */
    private function hydrateGroup(ClassMetadata $metadata, array $entries): void
    {
        if (count($metadata->idProperties) !== 1) {
            foreach ($entries as $key => $entry) {
                $owner = $entry['owner']->get();

                if ($owner === null) {
                    unset($entries[$key]);

                    continue;
                }

                $target = $this->entityManager->find($metadata->className, $entry['id']);
                $this->writeTarget($owner, $entry['property'], $target);
            }

            return;
        }

        $idProperty = $metadata->idProperties[0];
        $idMetadata = $metadata->properties[$idProperty];
        $unitOfWork = $this->entityManager->getUnitOfWork();
        $targets = [];
        $lookupEntries = [];
        $paramsByKey = [];

        foreach ($entries as $key => $entry) {
            $owner = $entry['owner']->get();

            if ($owner === null) {
                continue;
            }

            $identityKey = $this->entityManager->buildIdentityKey($metadata, [$idProperty => $entry['id']]);
            $existing = $unitOfWork->findByIdentityKey($identityKey);

            if ($existing !== null) {
                $deleted = $metadata->softDeleteProperty !== null
                    && ReflectionHelper::read($existing, $metadata->softDeleteProperty) !== null;
                $targets[$key] = $deleted ? null : $existing;

                continue;
            }

            $param = TypeConverter::toDatabase($entry['id'], $idMetadata->type);
            $lookupEntries[$key] = [
                'owner' => $owner,
                'property' => $entry['property'],
                'param' => $param,
            ];
            $paramsByKey[AssociationKey::associationParameterKey($param)] = $param;
        }

        if ($paramsByKey !== []) {
            $rowsByKey = $this->fetchRowsByParameter($metadata, $idProperty, $paramsByKey);
            $hydratedByParameter = [];

            foreach ($lookupEntries as $key => $entry) {
                $paramKey = AssociationKey::associationParameterKey($entry['param']);

                if (!array_key_exists($paramKey, $hydratedByParameter)) {
                    $row = $rowsByKey[$paramKey] ?? null;
                    $hydratedByParameter[$paramKey] = $row === null
                        ? null
                        : $this->hydrator->hydrateEntity($metadata, $row);
                }

                $targets[$key] = $hydratedByParameter[$paramKey];
            }
        }

        foreach ($entries as $key => $entry) {
            if (!array_key_exists($key, $targets)) {
                continue;
            }

            $owner = $entry['owner']->get();

            if ($owner === null) {
                continue;
            }

            $this->writeTarget($owner, $entry['property'], $targets[$key]);
        }
    }

    /**
     * @param array<string, mixed> $paramsByKey
     * @return array<string, array<string, mixed>>
     */
    private function fetchRowsByParameter(ClassMetadata $metadata, string $idProperty, array $paramsByKey): array
    {
        $driver = $this->entityManager->driverName();
        $idMetadata = $metadata->properties[$idProperty];
        $idColumn = SqlHelper::quoteColumn($idMetadata->columnName, $driver);
        $softColumn = $metadata->getSoftDeleteColumnName();
        $rowsByKey = [];

        foreach (array_chunk($paramsByKey, self::QUERY_CHUNK_SIZE, true) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            $sql = $this->entityManager->findBaseSql($metadata)
                . ' WHERE r.' . $idColumn . ' IN (' . $placeholders . ')';

            if ($softColumn !== null) {
                $sql .= ' AND r.' . SqlHelper::quoteColumn($softColumn, $driver) . ' IS NULL';
            }

            $rows = $this->entityManager->getConnection()->query($sql, array_values($chunk))->rows();

            foreach ($rows as $row) {
                $rowValues = $this->hydrator->rowIdentifierValues($metadata, $row);

                if (!array_key_exists($idProperty, $rowValues)) {
                    continue;
                }

                $rowParam = TypeConverter::toDatabase($rowValues[$idProperty], $idMetadata->type);
                $rowsByKey[AssociationKey::associationParameterKey($rowParam)] = $row;
            }
        }

        return $rowsByKey;
    }

    private function writeTarget(object $owner, string $property, ?object $target): void
    {
        if (ReflectionHelper::getProperty($owner::class, $property) === null) {
            return;
        }

        ReflectionHelper::write($owner, $property, $target);
    }
}
