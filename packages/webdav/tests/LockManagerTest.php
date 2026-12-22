<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebDav\Exceptions\LockedException;
use Renesans\WebDav\InMemoryLockStore;
use Renesans\WebDav\Lock;
use Renesans\WebDav\LockManager;
use Renesans\WebDav\LockScope;

final class LockManagerTest extends TestCase
{
    #[Test]
    public function createReturnsNormalizedLockWithUuidToken(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store);
        $now = \time();

        $lock = $manager->create('/docs/./file.txt', LockScope::Exclusive, Lock::DEPTH_ZERO, '<owner/>', 600, $now);

        $this->assertSame('/docs/file.txt', $lock->path);
        $this->assertSame(LockScope::Exclusive, $lock->scope);
        $this->assertSame(Lock::DEPTH_ZERO, $lock->depth);
        $this->assertSame('<owner/>', $lock->ownerXml);
        $this->assertSame(600, $lock->timeout);
        $this->assertSame($now, $lock->createdAt);
        $this->assertSame($now + 600, $lock->expiresAt);
        $this->assertMatchesRegularExpression(
            '/^opaquelocktoken:[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $lock->token,
        );
        $this->assertSame($lock, $store->get($lock->token));
    }

    #[Test]
    public function createClampsTimeout(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store, 10, 20);

        $default = $manager->create('/a', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $this->assertSame(10, $default->timeout);

        $tooLarge = $manager->create('/b', LockScope::Exclusive, Lock::DEPTH_ZERO, '', 100);
        $this->assertSame(20, $tooLarge->timeout);

        $tooSmall = $manager->create('/c', LockScope::Exclusive, Lock::DEPTH_ZERO, '', 0);
        $this->assertSame(1, $tooSmall->timeout);

        $negative = $manager->create('/d', LockScope::Exclusive, Lock::DEPTH_ZERO, '', -5);
        $this->assertSame(1, $negative->timeout);

        $highDefault = new LockManager($store, 100, 20);
        $clampedDefault = $highDefault->create('/e', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $this->assertSame(20, $clampedDefault->timeout);
    }

    #[Test]
    public function createRejectsInvalidDepth(): void
    {
        $manager = new LockManager(new InMemoryLockStore());

        $this->expectException(InvalidArgumentException::class);

        $manager->create('/a', LockScope::Exclusive, 1, '');
    }

    #[Test]
    public function findConflictsRejectsInvalidDepth(): void
    {
        $manager = new LockManager(new InMemoryLockStore());

        $this->expectException(InvalidArgumentException::class);

        $manager->findConflicts('/a', LockScope::Exclusive, 5);
    }

    #[Test]
    public function exclusiveConflictsWithExclusiveAndShared(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store);

        $manager->create('/a', LockScope::Shared, Lock::DEPTH_INFINITY, '');

        $conflicts = $manager->findConflicts('/a/b', LockScope::Exclusive, Lock::DEPTH_ZERO);
        $this->assertCount(1, $conflicts);

        $this->expectException(LockedException::class);
        $manager->create('/a/b', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
    }

    #[Test]
    public function sharedDoesNotConflictWithShared(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store);

        $first = $manager->create('/a', LockScope::Shared, Lock::DEPTH_INFINITY, '');
        $second = $manager->create('/a', LockScope::Shared, Lock::DEPTH_ZERO, '');

        $this->assertNotSame($first->token, $second->token);
        $this->assertSame([], $manager->findConflicts('/a', LockScope::Shared, Lock::DEPTH_ZERO));
    }

    #[Test]
    public function sharedConflictsWithExistingExclusive(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store);

        $manager->create('/a', LockScope::Exclusive, Lock::DEPTH_ZERO, '');

        $conflicts = $manager->findConflicts('/a', LockScope::Shared, Lock::DEPTH_ZERO);
        $this->assertCount(1, $conflicts);
    }

    #[Test]
    public function depthZeroLockDoesNotCoverChild(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store);

        $manager->create('/a', LockScope::Exclusive, Lock::DEPTH_ZERO, '');

        $this->assertSame([], $manager->findConflicts('/a/b', LockScope::Exclusive, Lock::DEPTH_INFINITY));
        $lock = $manager->create('/a/b', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $this->assertSame('/a/b', $lock->path);
    }

    #[Test]
    public function deepLockConflictsWithAncestorLockRequest(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store);

        $manager->create('/a/b', LockScope::Exclusive, Lock::DEPTH_ZERO, '');

        $conflicts = $manager->findConflicts('/a', LockScope::Exclusive, Lock::DEPTH_INFINITY);
        $this->assertCount(1, $conflicts);

        $this->expectException(LockedException::class);
        $manager->create('/a', LockScope::Exclusive, Lock::DEPTH_INFINITY, '');
    }

    #[Test]
    public function applicableLocksRespectScopeAndDepth(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store);

        $deep = $manager->create('/a', LockScope::Shared, Lock::DEPTH_INFINITY, '');
        $zero = $manager->create('/a/b', LockScope::Shared, Lock::DEPTH_ZERO, '');
        $other = $manager->create('/ab', LockScope::Exclusive, Lock::DEPTH_INFINITY, '');

        $applicable = $manager->getApplicableLocks('/a/b/c');
        $this->assertSame([$deep->token], \array_map(static fn (Lock $l): string => $l->token, $applicable));

        $exact = $manager->getApplicableLocks('/a/b');
        $this->assertSame(
            [$deep->token, $zero->token],
            \array_map(static fn (Lock $l): string => $l->token, $exact),
        );

        $this->assertSame([$other->token], \array_map(
            static fn (Lock $l): string => $l->token,
            $manager->getApplicableLocks('/ab/c'),
        ));
    }

    #[Test]
    public function descendantLocksOnlyIncludeStrictDescendants(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store);

        $root = $manager->create('/a', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $child = $manager->create('/a/b', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $grandchild = $manager->create('/a/b/c', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $sibling = $manager->create('/ab', LockScope::Exclusive, Lock::DEPTH_ZERO, '');

        $tokens = \array_map(
            static fn (Lock $l): string => $l->token,
            $manager->getDescendantLocks('/a'),
        );
        $this->assertSame([$child->token, $grandchild->token], $tokens);
        $this->assertNotContains($root->token, $tokens);
        $this->assertNotContains($sibling->token, $tokens);
    }

    #[Test]
    public function getRemovesExpiredLock(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store);

        $lock = $manager->create('/a', LockScope::Exclusive, Lock::DEPTH_ZERO, '', 5, \time() - 10);

        $this->assertNull($manager->get($lock->token));
        $this->assertNull($store->get($lock->token));
    }

    #[Test]
    public function activeLocksPurgesExpired(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store);
        $now = \time();

        $active = $manager->create('/a', LockScope::Exclusive, Lock::DEPTH_ZERO, '', 100, $now);
        $expired = $manager->create('/b', LockScope::Exclusive, Lock::DEPTH_ZERO, '', 5, $now - 10);

        $result = $manager->activeLocks();

        $this->assertSame([$active->token], \array_map(static fn (Lock $l): string => $l->token, $result));
        $this->assertNull($store->get($expired->token));
    }

    #[Test]
    public function refreshUpdatesTimeoutAndExpiry(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store, 60, 300);
        $now = \time();

        $lock = $manager->create('/a', LockScope::Exclusive, Lock::DEPTH_INFINITY, '<o/>', 60, $now);
        $refreshed = $manager->refresh($lock->token, 120, $now + 10);

        $this->assertNotNull($refreshed);
        $this->assertSame($lock->token, $refreshed->token);
        $this->assertSame($lock->createdAt, $refreshed->createdAt);
        $this->assertSame(120, $refreshed->timeout);
        $this->assertSame($now + 130, $refreshed->expiresAt);
        $this->assertSame($refreshed, $store->get($lock->token));
    }

    #[Test]
    public function refreshClampsTimeoutAndUsesDefault(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store, 60, 100);
        $now = \time();

        $lock = $manager->create('/a', LockScope::Exclusive, Lock::DEPTH_ZERO, '', 60, $now);
        $clamped = $manager->refresh($lock->token, 500, $now);
        $this->assertSame(100, $clamped?->timeout);

        $default = $manager->refresh($lock->token, null, $now);
        $this->assertSame(60, $default?->timeout);
    }

    #[Test]
    public function refreshReturnsNullForMissingOrExpiredLock(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store);

        $this->assertNull($manager->refresh('opaquelocktoken:missing'));

        $lock = $manager->create('/a', LockScope::Exclusive, Lock::DEPTH_ZERO, '', 10, \time() - 20);

        $this->assertNull($manager->refresh($lock->token));
        $this->assertNull($store->get($lock->token));
    }

    #[Test]
    public function refreshAtExactExpiryReturnsNull(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store);
        $now = \time();

        $lock = $manager->create('/a', LockScope::Exclusive, Lock::DEPTH_ZERO, '', 10, $now);

        $this->assertNull($manager->refresh($lock->token, 10, $now + 10));
    }

    #[Test]
    public function releaseDeletesExistingLockOnly(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store);

        $lock = $manager->create('/a', LockScope::Exclusive, Lock::DEPTH_ZERO, '');

        $this->assertTrue($manager->release($lock->token));
        $this->assertFalse($manager->release($lock->token));
        $this->assertSame([], $store->all());
    }

    #[Test]
    public function deleteUnderPathRemovesTreeOnly(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store);

        $root = $manager->create('/', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $a = $manager->create('/a', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $ab = $manager->create('/a/b', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $abc = $manager->create('/a/b/c', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $sibling = $manager->create('/ab', LockScope::Exclusive, Lock::DEPTH_ZERO, '');

        $manager->deleteUnderPath('/a');

        $this->assertNull($store->get($a->token));
        $this->assertNull($store->get($ab->token));
        $this->assertNull($store->get($abc->token));
        $this->assertNotNull($store->get($root->token));
        $this->assertNotNull($store->get($sibling->token));
    }

    #[Test]
    public function tokenValidForPathRespectsCoversAndExpiry(): void
    {
        $store = new InMemoryLockStore();
        $manager = new LockManager($store);
        $now = \time();

        $deep = $manager->create('/a', LockScope::Exclusive, Lock::DEPTH_INFINITY, '', 100, $now);
        $zero = $manager->create('/b', LockScope::Exclusive, Lock::DEPTH_ZERO, '', 100, $now);
        $expired = $manager->create('/c', LockScope::Exclusive, Lock::DEPTH_INFINITY, '', 5, $now - 10);

        $this->assertTrue($manager->tokenValidForPath($deep->token, '/a'));
        $this->assertTrue($manager->tokenValidForPath($deep->token, '/a/b/c'));
        $this->assertFalse($manager->tokenValidForPath($deep->token, '/ab'));
        $this->assertTrue($manager->tokenValidForPath($zero->token, '/b'));
        $this->assertFalse($manager->tokenValidForPath($zero->token, '/b/c'));
        $this->assertFalse($manager->tokenValidForPath($expired->token, '/c'));
        $this->assertFalse($manager->tokenValidForPath('opaquelocktoken:unknown', '/a'));
    }
}
