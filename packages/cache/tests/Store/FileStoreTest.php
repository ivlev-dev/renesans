<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests\Store;

require_once __DIR__ . '/../TestCase.php';
require_once __DIR__ . '/../Fixtures/CacheStatus.php';
require_once __DIR__ . '/../Fixtures/InjectionProbe.php';

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Cache\Exception\CacheException;
use Renesans\Cache\Store\CacheEntry;
use Renesans\Cache\Store\FileStore;
use Renesans\Cache\Tests\Fixtures\CacheStatus;
use Renesans\Cache\Tests\Fixtures\InjectionProbe;
use Renesans\Cache\Tests\TestCase;
use Renesans\Coroutine\Future;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class FileStoreTest extends TestCase
{
    #[Test]
    public function itStoresGetsDeletesAndClearsEntries(): void
    {
        $directory = $this->makeTempDirectory();
        $store = new FileStore($directory);

        self::assertNull($store->get('missing'));
        self::assertFalse($store->has('missing'));
        self::assertFalse($store->delete('missing'));

        $store->set('key', ['a' => 1], null);
        $entry = $store->get('key');

        self::assertInstanceOf(CacheEntry::class, $entry);
        self::assertSame(['a' => 1], $entry->value);
        self::assertNull($entry->expiresAt);
        self::assertTrue($store->has('key'));
        self::assertTrue($store->delete('key'));
        self::assertFalse($store->has('key'));

        $store->set('first', 'one', null);
        $store->set('second', 'two', null);
        self::assertTrue($store->clear());
        self::assertNull($store->get('first'));
        self::assertNull($store->get('second'));
        self::assertSame([], glob($directory . '/*.cache') ?: []);
    }

    #[Test]
    public function itSerializesNullArraysObjectsAndDates(): void
    {
        $directory = $this->makeTempDirectory();
        $store = new FileStore($directory, allowedClasses: [\stdClass::class, DateTimeImmutable::class]);
        $object = new \stdClass();
        $object->name = 'cache';
        $date = new DateTimeImmutable('2026-12-16 10:00:00');
        $values = [
            'null' => null,
            'array' => ['nested' => [1, 2, 3]],
            'object' => $object,
            'date' => $date,
        ];

        foreach ($values as $key => $value) {
            $store->set($key, $value, null);
        }

        self::assertNull($store->get('null')?->value);
        self::assertSame(['nested' => [1, 2, 3]], $store->get('array')?->value);
        self::assertEquals($object, $store->get('object')?->value);
        self::assertEquals($date, $store->get('date')?->value);
    }

    #[Test]
    public function itExpiresEntriesAndRemovesFiles(): void
    {
        $directory = $this->makeTempDirectory();
        $store = new FileStore($directory);
        $store->set('expiring', 'value', microtime(true) + 0.01);

        self::assertCount(1, glob($directory . '/*.cache') ?: []);
        usleep(20_000);

        self::assertNull($store->get('expiring'));
        self::assertSame([], glob($directory . '/*.cache') ?: []);

        $store->set('past', 'value', microtime(true) - 1);
        self::assertNull($store->get('past'));
        self::assertSame([], glob($directory . '/*.cache') ?: []);
    }

    #[Test]
    public function itKeepsEntriesWithoutTtl(): void
    {
        $directory = $this->makeTempDirectory();
        $store = new FileStore($directory);
        $store->set('forever', 'value', null);

        $entry = $store->get('forever');

        self::assertInstanceOf(CacheEntry::class, $entry);
        self::assertSame('value', $entry->value);
        self::assertNull($entry->expiresAt);
    }

    #[Test]
    public function itIsolatesNamespacesAndClearsOnlyOwnFiles(): void
    {
        $directory = $this->makeTempDirectory();
        $storeA = new FileStore($directory, 'namespace-a');
        $storeB = new FileStore($directory, 'namespace-b');
        $storeA->set('key', 'a', null);
        $storeB->set('key', 'b', null);
        file_put_contents($directory . '/unrelated.txt', 'keep');

        $initialA = $storeA->get('key');
        self::assertSame('a', $initialA?->value);
        $initialB = $storeB->get('key');
        self::assertSame('b', $initialB?->value);
        self::assertCount(2, glob($directory . '/*.cache') ?: []);

        self::assertTrue($storeA->clear());

        self::assertNull($storeA->get('key'));
        $remaining = $storeB->get('key');
        self::assertSame('b', $remaining?->value);
        self::assertCount(1, glob($directory . '/*.cache') ?: []);
        self::assertFileExists($directory . '/unrelated.txt');
    }

    #[Test]
    public function itUsesSafeHashedPathsForNestedAndSpecialKeys(): void
    {
        $directory = $this->makeTempDirectory();
        $store = new FileStore($directory);
        $key = '../../../etc/passwd\0 special:{}()/\\@ ключ';
        $store->set($key, 'value', null);

        self::assertSame('value', $store->get($key)?->value);
        self::assertCount(1, glob($directory . '/*.cache') ?: []);
        self::assertSame([], array_values(array_filter(
            scandir($directory) ?: [],
            static fn (string $entry): bool => $entry !== '.' && $entry !== '..' && is_dir($directory . '/' . $entry),
        )));
    }

    #[Test]
    public function itWritesAtomicallyWithoutLeavingTemporaryFiles(): void
    {
        $directory = $this->makeTempDirectory();
        $store = new FileStore($directory);
        $store->set('key', 'first', null);
        $store->set('key', 'second', null);

        $entries = array_values(array_filter(
            scandir($directory) ?: [],
            static fn (string $entry): bool => $entry !== '.' && $entry !== '..',
        ));

        self::assertCount(1, $entries);
        self::assertStringEndsWith('.cache', $entries[0]);
        self::assertSame('second', $store->get('key')?->value);
        self::assertSame(
            serialize(['expiresAt' => null, 'value' => 'second']),
            file_get_contents($directory . '/' . $entries[0]),
        );
    }

    #[Test]
    public function itTreatsCorruptedFilesAsMissesAndDeletesThem(): void
    {
        $directory = $this->makeTempDirectory();
        $store = new FileStore($directory);
        $store->set('broken', 'value', null);
        $files = glob($directory . '/*.cache') ?: [];
        self::assertCount(1, $files);
        file_put_contents($files[0], 'not a valid payload');

        self::assertNull($store->get('broken'));
        self::assertFileDoesNotExist($files[0]);

        $store->set('invalid', 'value', null);
        $files = glob($directory . '/*.cache') ?: [];
        self::assertCount(1, $files);
        file_put_contents($files[0], serialize(['value' => 'missing expires key']));

        self::assertNull($store->get('invalid'));
        self::assertFileDoesNotExist($files[0]);
    }

    #[Test]
    public function itSynchronizesLockedSectionsAcrossCoroutines(): void
    {
        $directory = $this->makeTempDirectory();
        $store = new FileStore($directory);
        $counter = 0;

        $this->runCoroutine(static function () use ($store, &$counter): void {
            $futures = [];

            for ($index = 0; $index < 4; $index++) {
                $futures[] = async(static function () use ($store, &$counter): void {
                    $store->withLock('counter', static function () use (&$counter): void {
                        $current = $counter;
                        delay(0.01);
                        $counter = $current + 1;
                    });
                });
            }

            Future::all($futures)->await();
        });

        self::assertSame(4, $counter);
    }

    #[Test]
    public function itCreatesDirectoriesRecursively(): void
    {
        $base = $this->makeTempDirectory();
        $directory = $base . '/nested/deep/cache';
        $store = new FileStore($directory);
        $store->set('key', 'value', null);

        self::assertDirectoryExists($directory);
        self::assertSame('value', $store->get('key')?->value);
    }

    #[Test]
    public function itThrowsWhenDirectoryCannotBeCreatedOrWritten(): void
    {
        $base = $this->makeTempDirectory();
        $file = $base . '/regular-file';
        file_put_contents($file, 'content');

        try {
            new FileStore($file);
            self::fail('Expected CacheException for file path');
        } catch (CacheException) {
            self::addToAssertionCount(1);
        }

        $readonly = $this->makeTempDirectory();
        chmod($readonly, 0555);

        try {
            new FileStore($readonly);
            self::fail('Expected CacheException for read-only directory');
        } catch (CacheException) {
            self::addToAssertionCount(1);
        }

        try {
            new FileStore('');
            self::fail('Expected CacheException for empty directory');
        } catch (CacheException) {
            self::addToAssertionCount(1);
        }

        try {
            new FileStore($base, 'namespace', '');
            self::fail('Expected CacheException for empty extension');
        } catch (CacheException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function itReusesCachedPathsAcrossDirectoryRecreation(): void
    {
        $directory = $this->makeTempDirectory();
        $store = new FileStore($directory);
        $store->set('repeat', 'first', null);
        self::assertSame('first', $store->get('repeat')?->value);

        $this->removePath($directory);
        $store->set('repeat', 'second', null);

        self::assertSame('second', $store->get('repeat')?->value);
        self::assertTrue($store->delete('repeat'));
        self::assertFalse($store->has('repeat'));
    }

    #[Test]
    public function itRejectsObjectsThatAreNotExplicitlyAllowed(): void
    {
        $directory = $this->makeTempDirectory();
        $store = new FileStore($directory);

        try {
            $store->set('object', new \stdClass(), null);
            self::fail('Expected CacheException for a disallowed object');
        } catch (CacheException) {
            self::addToAssertionCount(1);
        }

        try {
            $store->set('enum', CacheStatus::Active, null);
            self::fail('Expected CacheException for a disallowed enum');
        } catch (CacheException) {
            self::addToAssertionCount(1);
        }

        $store->set('scalar', 'plain', null);
        $store->set('array', ['nested' => ['value' => 1]], null);
        self::assertSame('plain', $store->get('scalar')?->value);
        self::assertSame(['nested' => ['value' => 1]], $store->get('array')?->value);
    }

    #[Test]
    public function itAllowsExplicitlyConfiguredObjectsAndEnums(): void
    {
        $directory = $this->makeTempDirectory();
        $store = new FileStore($directory, allowedClasses: [\stdClass::class, CacheStatus::class]);
        $object = new \stdClass();
        $object->name = 'cache';

        $store->set('object', $object, null);
        $store->set('enum', CacheStatus::Active, null);
        $store->set('nested', ['status' => CacheStatus::Inactive, 'object' => $object], null);

        self::assertEquals($object, $store->get('object')?->value);
        self::assertSame(CacheStatus::Active, $store->get('enum')?->value);
        self::assertEquals(
            ['status' => CacheStatus::Inactive, 'object' => $object],
            $store->get('nested')?->value,
        );

        try {
            $store->set('date', new DateTimeImmutable(), null);
            self::fail('Expected CacheException for a non-allowlisted class');
        } catch (CacheException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function itDoesNotInstantiateInjectedObjectsFromCacheFiles(): void
    {
        $directory = $this->makeTempDirectory();
        $store = new FileStore($directory);

        $probe = new InjectionProbe();
        $payloads = [
            serialize(['expiresAt' => null, 'value' => $probe]),
            serialize(['expiresAt' => null, 'value' => ['nested' => $probe]]),
        ];
        unset($probe);
        gc_collect_cycles();
        InjectionProbe::$wakeups = 0;
        InjectionProbe::$destructs = 0;

        foreach ($payloads as $index => $payload) {
            $key = 'injected-' . $index;
            $store->set($key, 'placeholder', null);
            $files = glob($directory . '/*.cache') ?: [];
            self::assertCount(1, $files);
            file_put_contents($files[0], $payload);

            self::assertNull($store->get($key));
            self::assertFileDoesNotExist($files[0]);
        }

        self::assertSame(0, InjectionProbe::$wakeups);
        self::assertSame(0, InjectionProbe::$destructs);
    }

    #[Test]
    public function itCreatesRestrictedDirectoriesAndFiles(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX permissions are not available on Windows');
        }

        $base = $this->makeTempDirectory();
        $directory = $base . '/nested/cache';
        $store = new FileStore($directory);

        self::assertSame(0700, fileperms($directory) & 0777);
        self::assertSame(0700, fileperms($base . '/nested') & 0777);

        $store->set('key', 'value', null);
        $files = glob($directory . '/*.cache') ?: [];
        self::assertCount(1, $files);
        self::assertSame(0600, fileperms($files[0]) & 0777);
    }

    #[Test]
    public function itKeepsPermissionsOfExistingDirectories(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX permissions are not available on Windows');
        }

        $directory = $this->makeTempDirectory();
        chmod($directory, 0750);
        $store = new FileStore($directory);
        $store->set('key', 'value', null);

        self::assertSame(0750, fileperms($directory) & 0777);
        self::assertSame('value', $store->get('key')?->value);
    }
}
