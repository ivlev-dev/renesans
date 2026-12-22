<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests;

require_once __DIR__ . '/TestCase.php';

use DateInterval;
use DateTimeImmutable;
use Generator;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Cache\Exception\InvalidArgumentException;
use Renesans\Cache\SimpleCache;
use Renesans\Cache\Store\FileStore;
use Renesans\Cache\Store\MemoryStore;
use Renesans\Cache\Store\StoreInterface;

final class SimpleCacheTest extends TestCase
{
    #[Test]
    public function itValidatesKeys(): void
    {
        $cache = new SimpleCache(new MemoryStore());
        $invalidKeys = [
            '',
            'a{b',
            'a}b',
            'a(b',
            'a)b',
            'a/b',
            'a\\b',
            'a@b',
            'a:b',
            [],
            123,
            null,
        ];

        foreach ($invalidKeys as $key) {
            foreach (['get', 'has', 'delete'] as $method) {
                try {
                    (new \ReflectionMethod($cache, $method))->invoke($cache, $key);
                    self::fail(sprintf('Expected InvalidArgumentException for %s', $method));
                } catch (InvalidArgumentException) {
                    self::addToAssertionCount(1);
                }
            }

            try {
                (new \ReflectionMethod($cache, 'set'))->invoke($cache, $key, 'value');
                self::fail('Expected InvalidArgumentException for set');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        try {
            $cache->getMultiple(['valid', 'bad:key']);
            self::fail('Expected InvalidArgumentException for getMultiple');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $cache->setMultiple(['valid' => 'value', 'bad/key' => 'value']);
            self::fail('Expected InvalidArgumentException for setMultiple');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $cache->deleteMultiple(['valid', 'bad@key']);
            self::fail('Expected InvalidArgumentException for deleteMultiple');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        self::assertFalse($cache->has('valid'));
    }

    #[Test]
    public function itSupportsValidKeysWithSpacesAndUnicode(): void
    {
        $cache = new SimpleCache(new MemoryStore());
        $keys = ['key with spaces', 'ключ-данных', 'a.b_c-1', 'numeric123'];

        foreach ($keys as $key) {
            self::assertTrue($cache->set($key, $key));
            self::assertTrue($cache->has($key));
            self::assertSame($key, $cache->get($key));
        }
    }

    #[Test]
    public function itGetsSetsDeletesAndClears(): void
    {
        $cache = new SimpleCache(new MemoryStore());

        self::assertNull($cache->get('missing'));
        self::assertSame('default', $cache->get('missing', 'default'));
        self::assertFalse($cache->has('missing'));
        self::assertFalse($cache->delete('missing'));

        self::assertTrue($cache->set('key', 'value'));
        self::assertTrue($cache->has('key'));
        self::assertSame('value', $cache->get('key', 'default'));
        self::assertTrue($cache->delete('key'));
        self::assertFalse($cache->has('key'));

        self::assertTrue($cache->set('null', null));
        self::assertTrue($cache->has('null'));
        self::assertNull($cache->get('null', 'default'));

        $cache->set('first', 'one');
        $cache->set('second', 'two');
        self::assertTrue($cache->clear());
        self::assertNull($cache->get('first'));
        self::assertNull($cache->get('second'));
    }

    #[Test]
    public function itResolvesTtlVariants(): void
    {
        $store = new MemoryStore();
        $cache = new SimpleCache($store);
        $before = microtime(true);

        self::assertTrue($cache->set('int', 'value', 10));
        $entry = $store->get('int');
        self::assertNotNull($entry);
        self::assertNotNull($entry->expiresAt);
        self::assertGreaterThanOrEqual($before + 10, $entry->expiresAt);
        self::assertLessThanOrEqual(microtime(true) + 10, $entry->expiresAt);

        self::assertTrue($cache->set('null', 'value', null));
        self::assertNull($store->get('null')?->expiresAt);

        self::assertTrue($cache->set('interval', 'value', new DateInterval('PT10S')));
        $intervalEntry = $store->get('interval');
        self::assertNotNull($intervalEntry?->expiresAt);
        self::assertGreaterThan(microtime(true) + 9, $intervalEntry->expiresAt);

        self::assertTrue($cache->set('zero', 'value', 0));
        self::assertFalse($cache->has('zero'));
        self::assertNull($store->get('zero'));

        $cache->set('negative', 'value');
        self::assertTrue($cache->set('negative', 'value', -5));
        self::assertFalse($cache->has('negative'));
        self::assertNull($store->get('negative'));

        $cache->set('negative-interval', 'value');
        $negative = new DateInterval('PT10S');
        $negative->invert = 1;
        self::assertTrue($cache->set('negative-interval', 'value', $negative));
        self::assertFalse($cache->has('negative-interval'));
        self::assertNull($store->get('negative-interval'));
    }

    #[Test]
    public function itRejectsInvalidTtlWithoutModifyingEntry(): void
    {
        $cache = new SimpleCache(new MemoryStore());
        $cache->set('key', 'original');

        foreach (['10', 1.5, [], new \stdClass(), true] as $ttl) {
            try {
                (new \ReflectionMethod($cache, 'set'))->invoke($cache, 'key', 'changed', $ttl);
                self::fail('Expected InvalidArgumentException for invalid TTL');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }

            try {
                (new \ReflectionMethod($cache, 'setMultiple'))->invoke($cache, ['key' => 'changed'], $ttl);
                self::fail('Expected InvalidArgumentException for invalid TTL in setMultiple');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame('original', $cache->get('key'));
    }

    #[Test]
    public function itGetsMultipleValuesIncludingDefaultsAndGenerators(): void
    {
        $cache = new SimpleCache(new MemoryStore());
        $cache->set('one', 1);
        $cache->set('null', null);
        $keys = (static function (): Generator {
            yield 'one';
            yield 'missing';
            yield 'null';
        })();

        $values = $cache->getMultiple($keys, 'default');

        self::assertSame(['one' => 1, 'missing' => 'default', 'null' => null], $values);
        self::assertSame(['one' => 1], iterator_to_array($cache->getMultiple(['one'])));

        $list = (static function (): Generator {
            yield 'one';
            yield 'two';
        })();
        self::assertSame(['one' => 1, 'two' => 'default'], $cache->getMultiple($list, 'default'));
    }

    #[Test]
    public function itSetsMultipleValuesWithGeneratorsAndTtl(): void
    {
        $store = new MemoryStore();
        $cache = new SimpleCache($store);
        $values = (static function (): Generator {
            yield 'one' => 1;
            yield 'two' => 2;
            yield 'one' => 3;
        })();

        self::assertTrue($cache->setMultiple($values, 10));
        self::assertSame(3, $cache->get('one'));
        self::assertSame(2, $cache->get('two'));
        $entry = $store->get('one');
        self::assertNotNull($entry?->expiresAt);
        self::assertGreaterThan(microtime(true), $entry->expiresAt);

        self::assertTrue($cache->setMultiple(['a' => 'x', 'b' => 'y']));
        self::assertSame('x', $cache->get('a'));
        self::assertSame('y', $cache->get('b'));

        self::assertTrue($cache->setMultiple(['c' => 'z'], 0));
        self::assertFalse($cache->has('c'));
    }

    #[Test]
    public function itDeletesMultipleValuesWithGenerators(): void
    {
        $cache = new SimpleCache(new MemoryStore());
        $cache->setMultiple(['one' => 1, 'two' => 2, 'three' => 3]);
        $keys = (static function (): Generator {
            yield 'one';
            yield 'two';
            yield 'missing';
        })();

        self::assertFalse($cache->deleteMultiple($keys));
        self::assertFalse($cache->has('one'));
        self::assertFalse($cache->has('two'));
        self::assertTrue($cache->has('three'));
        self::assertTrue($cache->deleteMultiple(['three']));
        self::assertFalse($cache->has('three'));
        self::assertTrue($cache->deleteMultiple([]));
    }

    #[Test]
    public function itIsolatesNamespaces(): void
    {
        $store = new MemoryStore();
        $cacheA = new SimpleCache($store, 'a');
        $cacheB = new SimpleCache($store, 'b');

        $cacheA->set('key', 'a');
        $cacheB->set('key', 'b');

        self::assertSame('a', $cacheA->get('key'));
        self::assertSame('b', $cacheB->get('key'));
        self::assertTrue($cacheA->delete('key'));
        self::assertFalse($cacheA->has('key'));
        self::assertTrue($cacheB->has('key'));
    }

    #[Test]
    public function itSerializesValuesWithFileStore(): void
    {
        $directory = $this->makeTempDirectory();
        $cache = new SimpleCache(new FileStore(
            $directory,
            allowedClasses: [\stdClass::class, DateTimeImmutable::class],
        ));
        $object = new \stdClass();
        $object->name = 'cache';
        $date = new DateTimeImmutable('2026-12-16 10:00:00');

        self::assertTrue($cache->set('null', null));
        self::assertTrue($cache->set('array', ['a' => [1, 2]]));
        self::assertTrue($cache->set('object', $object));
        self::assertTrue($cache->set('date', $date));

        self::assertNull($cache->get('null', 'default'));
        self::assertSame(['a' => [1, 2]], $cache->get('array'));
        self::assertEquals($object, $cache->get('object'));
        self::assertEquals($date, $cache->get('date'));
    }

    #[Test]
    public function itTreatsExpiredEntryReturnedByStoreAsMissAndDeletesIt(): void
    {
        $store = new class () implements StoreInterface {
            private ?\Renesans\Cache\Store\CacheEntry $entry = null;

            public function get(string $key): ?\Renesans\Cache\Store\CacheEntry
            {
                return $this->entry;
            }

            public function set(string $key, mixed $value, ?float $expiresAt): void
            {
                $this->entry = new \Renesans\Cache\Store\CacheEntry($value, $expiresAt);
            }

            public function delete(string $key): bool
            {
                $this->entry = null;

                return true;
            }

            public function clear(): bool
            {
                $this->entry = null;

                return true;
            }

            public function has(string $key): bool
            {
                return $this->entry !== null;
            }
        };
        $store->set('key', 'value', microtime(true) - 1);
        $cache = new SimpleCache($store);

        self::assertSame('default', $cache->get('key', 'default'));
        self::assertFalse($cache->has('key'));

        $store->set('key', 'value', microtime(true) - 1);
        self::assertSame(['key' => 'default', 'other' => 'default'], $cache->getMultiple(['key', 'other'], 'default'));
        self::assertFalse($store->has('key'));
    }
}
