<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests\Internal;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebDav\Internal\LockIndex;
use Renesans\WebDav\Lock;
use Renesans\WebDav\LockManager;
use Renesans\WebDav\LockScope;
use Renesans\WebDav\Tests\Support\CountingLockStore;

final class LockIndexTest extends TestCase
{
    #[Test]
    public function snapshotIsBuiltOnceAcrossAllQueries(): void
    {
        $store = new CountingLockStore();
        $manager = new LockManager($store);
        $deep = $manager->createUnchecked('/a', LockScope::Shared, Lock::DEPTH_INFINITY, '');
        $exact = $manager->createUnchecked('/a/b', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $other = $manager->createUnchecked('/ab', LockScope::Exclusive, Lock::DEPTH_INFINITY, '');
        $store->reset();
        $index = new LockIndex($manager);

        for ($i = 0; $i < 50; $i++) {
            $this->assertSame(
                [$deep->token, $exact->token],
                $this->tokens($index->getApplicableLocks('/a/b')),
            );
            $this->assertSame([$deep->token], $this->tokens($index->getApplicableLocks('/a/b/c')));
            $this->assertSame([$exact->token], $this->tokens($index->getDescendantLocks('/a')));
            $this->assertTrue($index->tokenValidForPath($deep->token, '/a/b/c'));
            $this->assertFalse($index->tokenValidForPath($other->token, '/a/b'));
            $this->assertSame($exact, $index->get($exact->token));
            $this->assertSame(
                [$deep->token, $exact->token],
                $this->tokens($index->findConflicts('/a/b', LockScope::Exclusive, Lock::DEPTH_ZERO)),
            );
        }

        $this->assertSame(1, $store->allCalls);
    }

    #[Test]
    public function applicableLocksRespectNestedAncestorsAndOrdering(): void
    {
        $manager = new LockManager(new CountingLockStore());
        $root = $manager->createUnchecked('/', LockScope::Shared, Lock::DEPTH_INFINITY, '');
        $middle = $manager->createUnchecked('/a', LockScope::Shared, Lock::DEPTH_INFINITY, '');
        $sibling = $manager->createUnchecked('/ab', LockScope::Exclusive, Lock::DEPTH_INFINITY, '');
        $zero = $manager->createUnchecked('/a/b', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $shallow = $manager->createUnchecked('/z', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $index = new LockIndex($manager);

        $this->assertSame(
            [$root->token, $middle->token, $zero->token],
            $this->tokens($index->getApplicableLocks('/a/b')),
        );
        $this->assertSame(
            [$root->token, $middle->token],
            $this->tokens($index->getApplicableLocks('/a/b/c')),
        );
        $this->assertSame(
            [$root->token, $sibling->token],
            $this->tokens($index->getApplicableLocks('/ab/c')),
        );
        $this->assertSame(
            [$root->token, $shallow->token],
            $this->tokens($index->getApplicableLocks('/z')),
        );
        $this->assertSame([$root->token], $this->tokens($index->getApplicableLocks('/z/child')));
    }

    #[Test]
    public function mutationsUpdateBuiltSnapshot(): void
    {
        $store = new CountingLockStore();
        $manager = new LockManager($store);
        $existing = $manager->createUnchecked('/a', LockScope::Exclusive, Lock::DEPTH_INFINITY, '');
        $index = new LockIndex($manager);
        $this->assertSame([$existing->token], $this->tokens($index->getApplicableLocks('/a/child')));
        $store->reset();

        $added = $manager->createUnchecked('/a/child', LockScope::Shared, Lock::DEPTH_ZERO, '');
        $index->addLock($added);

        $this->assertSame(
            [$existing->token, $added->token],
            $this->tokens($index->getApplicableLocks('/a/child')),
        );

        $refreshed = $manager->refresh($added->token, 100);
        $this->assertNotNull($refreshed);
        $index->addLock($refreshed);
        $this->assertSame($refreshed, $index->get($added->token));

        $index->remove($added->token);
        $this->assertNull($index->get($added->token));

        $index->addLock($added);
        $index->removeUnderPath('/a/child');
        $this->assertNull($index->get($added->token));
        $this->assertSame([], $index->getDescendantLocks('/a/child'));
        $this->assertSame([$existing->token], $this->tokens($index->getApplicableLocks('/a')));

        $index->invalidate();
        $store->reset();
        $this->assertSame([$existing->token], $this->tokens($index->getApplicableLocks('/a')));
        $this->assertSame(1, $store->allCalls);
    }

    #[Test]
    public function removeUnderPathKeepsSiblingPrefixesAndRemovesRootEverything(): void
    {
        $manager = new LockManager(new CountingLockStore());
        $a = $manager->createUnchecked('/a', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $ab = $manager->createUnchecked('/ab', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $abc = $manager->createUnchecked('/a/b/c', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $index = new LockIndex($manager);
        $index->getDescendantLocks('/');

        $index->removeUnderPath('/a');
        $this->assertNull($index->get($a->token));
        $this->assertNull($index->get($abc->token));
        $this->assertSame($ab, $index->get($ab->token));

        $index->removeUnderPath('/');
        $this->assertNull($index->get($ab->token));
        $this->assertSame([], $index->getDescendantLocks('/'));
    }

    #[Test]
    public function findConflictsRejectsInvalidDepth(): void
    {
        $index = new LockIndex(new LockManager(new CountingLockStore()));

        $this->expectException(InvalidArgumentException::class);
        $index->findConflicts('/a', LockScope::Exclusive, 1);
    }

    /**
     * @param list<Lock> $locks
     * @return list<string>
     */
    private function tokens(array $locks): array
    {
        return \array_map(static fn (Lock $lock): string => $lock->token, $locks);
    }

    #[Test]
    public function hasAnyLocksUsesSingleSnapshotAndReflectsMutations(): void
    {
        $store = new CountingLockStore();
        $manager = new LockManager($store);
        $index = new LockIndex($manager);
        $this->assertFalse($index->hasAnyLocks());
        $this->assertSame(1, $store->allCalls);

        $lock = $manager->createUnchecked('/a', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $index->addLock($lock);
        $this->assertTrue($index->hasAnyLocks());
        $this->assertSame(1, $store->allCalls);

        $index->remove($lock->token);
        $this->assertFalse($index->hasAnyLocks());
        $this->assertSame(1, $store->allCalls);
    }
}
