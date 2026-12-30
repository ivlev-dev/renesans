<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Cache\CacheItemPool;
use Renesans\Cache\Exception\CacheException;
use Renesans\Cache\Exception\InvalidArgumentException;
use Renesans\Cache\Internal\ValueSerializer;
use Renesans\Cache\Store\FileStore;
use Renesans\Cache\Store\MemoryStore;
use Renesans\Cache\TagAwareCacheItemPool;

final class ThrowingUnserializeValue
{
    /**
     * @param array<array-key, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new \RuntimeException('unserialize boom');
    }
}

final class StoreHardeningTest extends TestCase
{
    #[Test]
    public function valueSerializerTreatsThrowingUnserializeAsInvalidPayload(): void
    {
        $serializer = new ValueSerializer([ThrowingUnserializeValue::class]);
        $raw = serialize(new ThrowingUnserializeValue());

        $decoded = $serializer->decode($raw);

        self::assertFalse($decoded['valid']);
        self::assertNull($decoded['value']);
    }

    #[Test]
    public function fileStoreValidatesExtensionAndCleansStaleTemporaryFiles(): void
    {
        $directory = $this->makeTempDirectory();

        foreach (['', 'cache', '.cache/x', '..', '.'] as $extension) {
            try {
                new FileStore($directory, 'ns', $extension);
                self::fail('Invalid extension must be rejected: ' . $extension);
            } catch (CacheException) {
                self::addToAssertionCount(1);
            }
        }

        $store = new FileStore($directory, 'ns');
        $store->set('key', 'value', null);
        $store->withLock('key', static function (): void {
        });

        $temporary = $directory . '/' . hash('sha256', 'ns') . '_file.tmp.123';
        file_put_contents($temporary, 'partial');
        $lock = glob($directory . '/.*_lock_*.lock');
        self::assertNotEmpty($lock);

        self::assertTrue($store->clear());
        self::assertFileDoesNotExist($temporary);
        self::assertNull($store->get('key'));
        self::assertSame([], glob($directory . '/.*_lock_*.lock'));
    }

    #[Test]
    public function tagAwareIndexesUseConfiguredTtlAndSharedBatch(): void
    {
        $inner = new CacheItemPool(new MemoryStore());
        $pool = new TagAwareCacheItemPool($inner, 'renesans_tag_', 120);
        $item = $pool->getItem('tagged');
        $item->set('value')->expiresAfter(60);

        self::assertTrue($pool->saveWithTags($item, ['users', 'list']));

        $tagIndex = $inner->getItem('renesans_tag_tag.' . hash('sha256', 'users'));
        self::assertTrue($tagIndex->isHit());
        self::assertInstanceOf(\Renesans\Cache\CacheItem::class, $tagIndex);
        self::assertNotNull($tagIndex->getExpiresAt());
        self::assertGreaterThan(microtime(true), $tagIndex->getExpiresAt());

        $itemTags = $inner->getItem('renesans_tag_item.' . hash('sha256', 'tagged'));
        self::assertTrue($itemTags->isHit());
        self::assertInstanceOf(\Renesans\Cache\CacheItem::class, $itemTags);
        self::assertNotNull($itemTags->getExpiresAt());

        self::assertTrue($pool->invalidateTag('users'));
        self::assertFalse($pool->hasItem('tagged'));
        self::assertFalse($inner->hasItem('renesans_tag_tag.' . hash('sha256', 'users')));
    }

    #[Test]
    public function tagAwareRejectsInvalidIndexTtl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new TagAwareCacheItemPool(new CacheItemPool(new MemoryStore()), 'renesans_tag_', 0);
    }
}
