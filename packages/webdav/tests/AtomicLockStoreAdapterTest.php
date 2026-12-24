<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebDav\AtomicLockStoreAdapter;
use Renesans\WebDav\Exceptions\LockedException;
use Renesans\WebDav\Lock;
use Renesans\WebDav\LockManager;
use Renesans\WebDav\LockScope;
use Renesans\WebDav\Tests\Support\FileBackedLockStore;
use RuntimeException;

final class AtomicLockStoreAdapterTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = \sys_get_temp_dir() . '/renesans-webdav-adapter-' . \bin2hex(\random_bytes(8));
        $created = \mkdir($this->directory, 0700, true);
        $this->assertTrue($created);
    }

    protected function tearDown(): void
    {
        if (!\is_dir($this->directory)) {
            return;
        }

        $files = \glob($this->directory . '/*');
        $paths = $files === false ? [] : $files;

        foreach ($paths as $path) {
            if (\is_file($path) || \is_link($path)) {
                @\unlink($path);
            }
        }

        @\rmdir($this->directory);
    }

    #[Test]
    public function delegatesStoreOperationsAndRunsTransaction(): void
    {
        $inner = new FileBackedLockStore($this->directory);
        $calls = 0;
        $adapter = new AtomicLockStoreAdapter($inner, static function (callable $operation) use (&$calls): mixed {
            $calls++;

            return $operation();
        });
        $lock = new Lock('opaquelocktoken:adapter', '/a', LockScope::Exclusive, Lock::DEPTH_ZERO, '', 60);

        $adapter->save($lock);
        $this->assertEquals($lock, $adapter->get($lock->token));
        $this->assertEquals([$lock], $adapter->all());

        $result = $adapter->transaction(static fn (): int => 7);
        $this->assertSame(7, $result);
        $this->assertSame(1, $calls);

        $adapter->delete($lock->token);
        $this->assertNull($inner->get($lock->token));
    }

    #[Test]
    public function transactionPropagatesRunnerAndOperationFailures(): void
    {
        $inner = new FileBackedLockStore($this->directory);
        $adapter = new AtomicLockStoreAdapter($inner, static function (callable $operation): mixed {
            return $operation();
        });

        $message = null;

        try {
            $adapter->transaction(static function (): void {
                throw new RuntimeException('operation failed');
            });
        } catch (RuntimeException $exception) {
            $message = $exception->getMessage();
        }

        $this->assertSame('operation failed', $message);

        $failing = new AtomicLockStoreAdapter($inner, static function (callable $operation): mixed {
            throw new RuntimeException('runner failed');
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('runner failed');
        $failing->transaction(static fn (): int => 1);
    }

    #[Test]
    public function lockManagerUsesAdapterTransactionForConflictCheck(): void
    {
        $inner = new FileBackedLockStore($this->directory);
        $calls = 0;
        $adapter = new AtomicLockStoreAdapter($inner, static function (callable $operation) use (&$calls): mixed {
            $calls++;

            return $operation();
        });
        $manager = new LockManager($adapter);

        $first = $manager->create('/a', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
        $this->assertSame(1, $calls);

        try {
            $manager->create('/a', LockScope::Exclusive, Lock::DEPTH_ZERO, '');
            $this->fail('Expected LockedException');
        } catch (LockedException) {
            $this->assertSame(2, $calls);
        }

        $this->assertNotNull($adapter->get($first->token));
    }
}
