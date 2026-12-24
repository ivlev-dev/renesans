<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

use WeakMap;
use WeakReference;

/**
 * Restorable snapshot of UnitOfWork state captured before flush operations.
 *
 * @internal
 */
final class UnitOfWorkSnapshot
{
    /** @var WeakMap<object, EntityState> */
    public WeakMap $managed;

    /** @var array<string, WeakReference<object>> */
    public array $identityMap = [];

    public int $identityMapSweepThreshold = UnitOfWorkState::IDENTITY_MAP_MIN_SWEEP;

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

    /** @var WeakMap<object, array<string, mixed>> */
    public WeakMap $entityProperties;

    public bool $syncMutated = false;

    public function __construct()
    {
        $this->managed = new WeakMap();
        $this->proxies = new WeakMap();
        $this->m2mSnapshots = new WeakMap();
        $this->entityProperties = new WeakMap();
    }
}
