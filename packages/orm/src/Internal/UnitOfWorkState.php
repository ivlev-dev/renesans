<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

use Renesans\Orm\Metadata\ClassMetadata;
use WeakMap;
use WeakReference;

/**
 * Mutable identity map and pending-change state shared by UnitOfWork collaborators.
 *
 * @internal
 */
final class UnitOfWorkState
{
    public const IDENTITY_MAP_MIN_SWEEP = 64;

    /** @var WeakMap<object, EntityState> */
    public WeakMap $managed;

    /** @var array<string, WeakReference<object>> */
    public array $identityMap = [];

    public int $identityMapSweepThreshold = self::IDENTITY_MAP_MIN_SWEEP;

    /** @var WeakMap<object, true> */
    public WeakMap $proxies;

    /** @var array<int, object> */
    public array $scheduledInserts = [];

    /** @var array<int, object> */
    public array $scheduledDeletes = [];

    /** @var array<int, array<string, mixed>> */
    public array $scheduledUpdates = [];

    /** @var array<int, true> */
    public array $newlyInserted = [];

    /** @var list<object> */
    public array $lastAffected = [];

    /** @var WeakMap<object, array<string, array<string, mixed>>> */
    public WeakMap $m2mSnapshots;

    public function __construct()
    {
        $this->managed = new WeakMap();
        $this->proxies = new WeakMap();
        $this->m2mSnapshots = new WeakMap();
    }

    public function clear(): void
    {
        $this->managed = new WeakMap();
        $this->proxies = new WeakMap();
        $this->identityMap = [];
        $this->identityMapSweepThreshold = self::IDENTITY_MAP_MIN_SWEEP;
        $this->scheduledInserts = [];
        $this->scheduledDeletes = [];
        $this->scheduledUpdates = [];
        $this->newlyInserted = [];
        $this->lastAffected = [];
        $this->m2mSnapshots = new WeakMap();
    }

    public function createSnapshot(): UnitOfWorkSnapshot
    {
        $snapshot = new UnitOfWorkSnapshot();

        foreach ($this->managed as $entity => $state) {
            $snapshot->managed[$entity] = new EntityState($state->class, $state->snapshot);
        }

        foreach ($this->proxies as $entity => $value) {
            $snapshot->proxies[$entity] = $value;
        }

        foreach ($this->m2mSnapshots as $entity => $snapshots) {
            $snapshot->m2mSnapshots[$entity] = $snapshots;
        }

        $snapshot->identityMap = $this->identityMap;
        $snapshot->identityMapSweepThreshold = $this->identityMapSweepThreshold;
        $snapshot->scheduledInserts = $this->scheduledInserts;
        $snapshot->scheduledDeletes = $this->scheduledDeletes;
        $snapshot->scheduledUpdates = $this->scheduledUpdates;
        $snapshot->newlyInserted = $this->newlyInserted;
        $snapshot->lastAffected = $this->lastAffected;

        return $snapshot;
    }

    public function restoreSnapshot(UnitOfWorkSnapshot $snapshot): void
    {
        $this->managed = $snapshot->managed;
        $this->proxies = $snapshot->proxies;
        $this->m2mSnapshots = $snapshot->m2mSnapshots;
        $this->identityMap = $snapshot->identityMap;
        $this->identityMapSweepThreshold = $snapshot->identityMapSweepThreshold;
        $this->scheduledInserts = $snapshot->scheduledInserts;
        $this->scheduledDeletes = $snapshot->scheduledDeletes;
        $this->scheduledUpdates = $snapshot->scheduledUpdates;
        $this->newlyInserted = $snapshot->newlyInserted;
        $this->lastAffected = $snapshot->lastAffected;
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public function registerManagedWithIdentity(
        object $entity,
        ClassMetadata $metadata,
        array $snapshot,
        ?string $key,
    ): void {
        $this->managed[$entity] = new EntityState($metadata->className, $snapshot);
        unset($this->proxies[$entity], $this->m2mSnapshots[$entity]);

        if ($key !== null) {
            $this->storeIdentityReference($key, $entity);
        }
    }

    public function forgetProxy(object $proxy, string $key): void
    {
        unset($this->proxies[$proxy]);

        if (isset($this->identityMap[$key]) && $this->identityMap[$key]->get() === $proxy) {
            unset($this->identityMap[$key]);
        }
    }

    public function findByIdentityKey(string $key): ?object
    {
        if (!isset($this->identityMap[$key])) {
            return null;
        }

        $entity = $this->identityMap[$key]->get();

        if ($entity === null || (!isset($this->managed[$entity]) && !isset($this->proxies[$entity]))) {
            unset($this->identityMap[$key]);

            return null;
        }

        return $entity;
    }

    public function storeIdentityReference(string $key, object $entity): void
    {
        $this->identityMap[$key] = WeakReference::create($entity);
        $this->pruneIdentityMapIfNeeded();
    }

    public function pruneIdentityMapIfNeeded(): void
    {
        if (count($this->identityMap) < $this->identityMapSweepThreshold) {
            return;
        }

        $alive = 0;

        foreach ($this->identityMap as $key => $reference) {
            $entity = $reference->get();

            if ($entity === null || (!isset($this->managed[$entity]) && !isset($this->proxies[$entity]))) {
                unset($this->identityMap[$key]);
                continue;
            }

            $alive++;
        }

        $this->identityMapSweepThreshold = max(self::IDENTITY_MAP_MIN_SWEEP, $alive * 2);
    }

    public function contains(object $entity): bool
    {
        if (isset($this->managed[$entity])) {
            return true;
        }

        $id = spl_object_id($entity);

        return isset($this->scheduledInserts[$id]) && $this->scheduledInserts[$id] === $entity;
    }

    public function isScheduledInsert(object $entity): bool
    {
        $id = spl_object_id($entity);

        return isset($this->scheduledInserts[$id]) && $this->scheduledInserts[$id] === $entity;
    }

    public function cancelScheduledChanges(object $entity): void
    {
        $id = spl_object_id($entity);
        unset(
            $this->scheduledInserts[$id],
            $this->scheduledDeletes[$id],
            $this->scheduledUpdates[$id],
        );
    }

    /**
     * @return list<object>
     */
    public function getManagedEntities(): array
    {
        $entities = [];

        foreach ($this->managed as $entity => $_state) {
            $entities[] = $entity;
        }

        return $entities;
    }

    /**
     * @return list<object>
     */
    public function getKnownEntities(): array
    {
        $map = [];

        foreach ($this->managed as $entity => $_state) {
            $map[spl_object_id($entity)] = $entity;
        }

        foreach ($this->scheduledInserts as $id => $entity) {
            $map[$id] = $entity;
        }

        foreach ($this->scheduledDeletes as $id => $entity) {
            $map[$id] = $entity;
        }

        return array_values($map);
    }
}
