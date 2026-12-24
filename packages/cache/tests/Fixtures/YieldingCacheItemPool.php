<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests\Fixtures;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Renesans\Cache\CacheItemPool;
use Renesans\Cache\Store\MemoryStore;
use Renesans\Coroutine\Coroutine;

use function Renesans\Coroutine\delay;

final class YieldingCacheItemPool implements CacheItemPoolInterface
{
    private readonly CacheItemPoolInterface $inner;

    public function __construct(
        private readonly float $delaySeconds = 0.01,
        ?CacheItemPoolInterface $inner = null,
    ) {
        $this->inner = $inner ?? new CacheItemPool(new MemoryStore());
    }

    public function getItem(mixed $key): CacheItemInterface
    {
        $this->pause();

        return $this->inner->getItem($key);
    }

    /**
     * @return iterable<string, CacheItemInterface>
     */
    public function getItems(array $keys = []): iterable
    {
        $this->pause();

        return $this->inner->getItems($keys);
    }

    public function hasItem(mixed $key): bool
    {
        $this->pause();

        return $this->inner->hasItem($key);
    }

    public function clear(): bool
    {
        $this->pause();

        return $this->inner->clear();
    }

    public function deleteItem(mixed $key): bool
    {
        $this->pause();

        return $this->inner->deleteItem($key);
    }

    public function deleteItems(array $keys): bool
    {
        $this->pause();

        return $this->inner->deleteItems($keys);
    }

    public function save(CacheItemInterface $item): bool
    {
        $this->pause();

        return $this->inner->save($item);
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        $this->pause();

        return $this->inner->saveDeferred($item);
    }

    public function commit(): bool
    {
        $this->pause();

        return $this->inner->commit();
    }

    private function pause(): void
    {
        if ($this->delaySeconds > 0.0 && Coroutine::getCurrent() !== null) {
            delay($this->delaySeconds);
        }
    }
}
