<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebDav\FileLockStore;
use Renesans\WebDav\Lock;
use Renesans\WebDav\LockScope;
use RuntimeException;

final class FileLockStoreTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = \sys_get_temp_dir() . '/renesans-webdav-lockstore-' . \bin2hex(\random_bytes(8));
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
    public function saveGetAllDeleteRoundTripPreservesFields(): void
    {
        $store = new FileLockStore($this->directory);
        $lock = new Lock(
            'opaquelocktoken:test',
            '/docs/file.txt',
            LockScope::Shared,
            Lock::DEPTH_ZERO,
            '<owner/>',
            120,
            \time() + 120,
            \time(),
        );

        $store->save($lock);

        $loaded = $store->get($lock->token);
        $this->assertEquals($lock, $loaded);
        $all = $store->all();
        $this->assertCount(1, $all);
        $this->assertEquals($lock, $all[0]);

        $store->delete($lock->token);
        $this->assertNull($store->get($lock->token));
        $this->assertSame([], $store->all());
    }

    #[Test]
    public function saveReplacesExistingEntryAtomically(): void
    {
        $store = new FileLockStore($this->directory);
        $lock = new Lock('opaquelocktoken:one', '/a', LockScope::Exclusive, Lock::DEPTH_INFINITY, '', 60);
        $store->save($lock);
        $updated = $lock->withTimeout(300, \time());
        $store->save($updated);

        $this->assertEquals($updated, $store->get($lock->token));
        $files = \glob($this->directory . '/*.tmp');
        $this->assertSame([], $files === false ? [] : $files);
    }

    #[Test]
    public function transactionReturnsResultAndIsReentrant(): void
    {
        $store = new FileLockStore($this->directory);
        $result = $store->transaction(static function () use ($store): string {
            $inner = $store->transaction(static fn (): int => 21);

            return 'value-' . ($inner * 2);
        });

        $this->assertSame('value-42', $result);
    }

    #[Test]
    public function transactionReleasesLockAfterException(): void
    {
        $store = new FileLockStore($this->directory);

        $message = null;

        try {
            $store->transaction(static function (): void {
                throw new RuntimeException('operation failed');
            });
        } catch (RuntimeException $exception) {
            $message = $exception->getMessage();
        }

        $this->assertSame('operation failed', $message);
        $value = $store->transaction(static fn (): string => 'ok');
        $this->assertSame('ok', $value);
    }

    #[Test]
    public function corruptLockFileThrows(): void
    {
        $store = new FileLockStore($this->directory);
        \file_put_contents($this->directory . '/' . \sha1('broken') . '.lock', '{not-json');

        $this->expectException(RuntimeException::class);
        $store->get('broken');
    }
}
