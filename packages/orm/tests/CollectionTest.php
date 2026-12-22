<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Orm\Collection\ArrayCollection;
use Renesans\Orm\Collection\PersistentCollection;
use stdClass;

final class CollectionTest extends TestCase
{
    #[Test]
    public function arrayCollectionIndexedContainsHandlesObjectsScalarsAndDuplicates(): void
    {
        $first = new stdClass();
        $second = new stdClass();
        $collection = new ArrayCollection([$first, 1, '1', true, null, $first, 1.5, [1, 2]]);

        self::assertTrue($collection->contains($first));
        self::assertTrue($collection->contains($second) === false);
        self::assertTrue($collection->contains(1));
        self::assertTrue($collection->contains('1'));
        self::assertTrue($collection->contains(true));
        self::assertTrue($collection->contains(null));
        self::assertTrue($collection->contains(1.5));
        self::assertTrue($collection->contains([1, 2]));

        self::assertSame($first, $collection->remove($first));
        self::assertTrue($collection->contains($first));
        self::assertSame($first, $collection->remove($first));
        self::assertFalse($collection->contains($first));
        self::assertNull($collection->remove($first));
        self::assertTrue($collection->contains(1));
    }

    #[Test]
    public function arrayCollectionIndexStaysConsistentWithOffsets(): void
    {
        $collection = new ArrayCollection(['a', 'b', 'a']);
        $collection[1] = 'c';
        self::assertFalse($collection->contains('b'));
        self::assertTrue($collection->contains('c'));
        self::assertTrue($collection->contains('a'));

        $collection[] = 'd';
        self::assertTrue($collection->contains('d'));

        $collection[2] = 'd';
        self::assertTrue($collection->contains('a'));
        self::assertTrue($collection->contains('d'));

        unset($collection[0]);
        self::assertFalse($collection->contains('a'));
        self::assertTrue($collection->contains('d'));

        $collection->clear();
        self::assertFalse($collection->contains('d'));
        self::assertSame(0, $collection->count());
    }

    #[Test]
    public function persistentCollectionLoadsIndexAndKeepsItInSync(): void
    {
        $loaded = new stdClass();
        $loadedCalls = 0;
        $collection = new PersistentCollection(loader: static function () use (&$loadedCalls, $loaded): array {
            $loadedCalls++;

            return [$loaded, 'b', 'b'];
        });

        self::assertFalse($collection->isInitialized());
        self::assertTrue($collection->contains($loaded));
        self::assertSame(1, $loadedCalls);
        self::assertTrue($collection->contains('b'));

        self::assertTrue($collection->add('c'));
        self::assertFalse($collection->add('c'));
        self::assertTrue($collection->contains('c'));

        self::assertSame('b', $collection->remove('b'));
        self::assertTrue($collection->contains('b'));
        self::assertSame('b', $collection->remove('b'));
        self::assertFalse($collection->contains('b'));
        self::assertTrue($collection->contains('c'));
    }

    #[Test]
    public function persistentCollectionOffsetsAndClearUpdateTheIndex(): void
    {
        $first = new stdClass();
        $second = new stdClass();
        $collection = new PersistentCollection();
        $collection->initializeWith([$first, 'same']);

        $collection[0] = $second;
        self::assertFalse($collection->contains($first));
        self::assertTrue($collection->contains($second));

        $collection[] = null;
        self::assertTrue($collection->contains(null));

        unset($collection[1]);
        self::assertFalse($collection->contains('same'));
        self::assertTrue($collection->contains($second));

        $collection->clear();
        self::assertFalse($collection->contains($second));
        self::assertFalse($collection->contains(null));
        self::assertTrue($collection->isEmpty());
    }
}
