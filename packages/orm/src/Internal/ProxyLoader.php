<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

use Renesans\Orm\EntityManager;
use Renesans\Orm\Metadata\ClassMetadata;
use WeakReference;

/**
 * Batches proxy initialization (lazy to-one references) and hydrates proxies.
 *
 * @internal
 */
final class ProxyLoader
{
    private const QUERY_CHUNK_SIZE = 500;

    /** @var array<string, array{metadata: ClassMetadata, proxies: array<string, array{proxy: WeakReference<object>, values: array<string, mixed>}>}> */
    private array $pendingProxies = [];

    private readonly EntityManager $entityManager;

    private readonly Hydrator $hydrator;

    public function __construct(EntityManager $entityManager, Hydrator $hydrator)
    {
        $this->entityManager = $entityManager;
        $this->hydrator = $hydrator;
    }

    public function clear(): void
    {
        $this->pendingProxies = [];
    }

    public function flushForMetadata(ClassMetadata $metadata): void
    {
        $this->flushProxyGroup($this->proxyGroupKey($metadata));
    }

    public function proxyGroupKey(ClassMetadata $metadata): string
    {
        return strtolower($metadata->className);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function registerPendingProxy(
        ClassMetadata $metadata,
        object $proxy,
        array $values,
        ?string $identityKey = null,
    ): void {
        $groupKey = $this->proxyGroupKey($metadata);

        if (!isset($this->pendingProxies[$groupKey])) {
            $this->pendingProxies[$groupKey] = [
                'metadata' => $metadata,
                'proxies' => [],
            ];
        }

        $key = $identityKey ?? $this->entityManager->buildIdentityKey($metadata, $values);
        $this->pendingProxies[$groupKey]['proxies'][$key] = [
            'proxy' => WeakReference::create($proxy),
            'values' => $values,
        ];
    }

    public function flushProxyGroup(string $groupKey): void
    {
        $batch = $this->pendingProxies[$groupKey] ?? null;

        if ($batch === null) {
            return;
        }

        unset($this->pendingProxies[$groupKey]);
        $metadata = $batch['metadata'];
        $entries = $batch['proxies'];
        $this->hydrator->withHydrationBatch(function () use ($metadata, $entries): void {
            $this->hydrateProxyBatch($metadata, $entries);
        });
    }

    /**
     * @param array<string, array{proxy: WeakReference<object>, values: array<string, mixed>}> $entries
     */
    private function hydrateProxyBatch(ClassMetadata $metadata, array $entries): void
    {
        if ($entries === []) {
            return;
        }

        if (count($metadata->idProperties) !== 1) {
            foreach ($entries as $entryKey => $entry) {
                $proxy = $entry['proxy']->get();

                if ($proxy === null) {
                    continue;
                }

                $row = $this->entityManager->fetchRowByIdentifier($metadata, $entry['values']);

                if ($row !== null) {
                    $this->hydrateProxyInstance($proxy, $metadata, $row);
                } else {
                    $this->entityManager->getUnitOfWork()->forgetProxy($proxy, (string) $entryKey);
                }
            }

            return;
        }

        $idProperty = $metadata->idProperties[0];
        $idMetadata = $metadata->properties[$idProperty];
        $paramsByKey = [];

        foreach ($entries as $entry) {
            $param = TypeConverter::toDatabase($entry['values'][$idProperty] ?? null, $idMetadata->type);
            $paramsByKey[AssociationKey::associationParameterKey($param)] = $param;
        }

        $driver = $this->entityManager->driverName();
        $softColumn = $metadata->getSoftDeleteColumnName();
        $rowsByKey = [];

        foreach (array_chunk($paramsByKey, self::QUERY_CHUNK_SIZE, true) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            $sql = $this->entityManager->findBaseSql($metadata)
                . ' WHERE r.' . SqlHelper::quoteColumn($idMetadata->columnName, $driver)
                . ' IN (' . $placeholders . ')';

            if ($softColumn !== null) {
                $sql .= ' AND r.' . SqlHelper::quoteColumn($softColumn, $driver) . ' IS NULL';
            }

            $rows = $this->entityManager->getConnection()->query($sql, array_values($chunk))->rows();

            foreach ($rows as $row) {
                $rowValues = $this->hydrator->rowIdentifierValues($metadata, $row);

                if ($rowValues === []) {
                    continue;
                }

                $param = TypeConverter::toDatabase($rowValues[$idProperty] ?? null, $idMetadata->type);
                $rowsByKey[AssociationKey::associationParameterKey($param)] = $row;
            }
        }

        foreach ($entries as $entryKey => $entry) {
            $proxy = $entry['proxy']->get();

            if ($proxy === null) {
                continue;
            }

            $param = TypeConverter::toDatabase($entry['values'][$idProperty] ?? null, $idMetadata->type);
            $row = $rowsByKey[AssociationKey::associationParameterKey($param)] ?? null;

            if ($row === null) {
                $this->entityManager->getUnitOfWork()->forgetProxy($proxy, (string) $entryKey);

                continue;
            }

            $this->hydrateProxyInstance($proxy, $metadata, $row);
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateProxyInstance(object $proxy, ClassMetadata $metadata, array $row): void
    {
        $this->hydrator->hydrateInto($proxy, $metadata, $row);
        $snapshot = $this->hydrator->buildSnapshot($metadata, $proxy);
        $values = $this->entityManager->getIdentifierValues($metadata, $proxy);
        $identityKey = $this->entityManager->buildIdentityKey($metadata, $values);
        $this->entityManager->getUnitOfWork()->registerManagedWithIdentity($proxy, $metadata, $snapshot, $identityKey);
        $this->entityManager->getUnitOfWork()->cancelScheduledChanges($proxy);
        $markInitialized = [$proxy, 'renesansProxyMarkInitialized'];

        if (is_callable($markInitialized)) {
            $markInitialized();
        }

        $this->hydrator->queuePostLoad($proxy);
    }
}
