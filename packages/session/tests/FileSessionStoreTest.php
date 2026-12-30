<?php

declare(strict_types=1);

namespace Renesans\Session\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Session\FileSessionStore;
use Renesans\Session\InvalidSessionException;
use Renesans\Session\SessionCodec;
use Renesans\Session\SessionStoreException;

final class FileSessionStoreTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $directories = [];

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            $this->removeDirectory($directory);
        }

        $this->directories = [];
    }

    #[Test]
    public function itStoresReadsOverwritesAndDestroysSessions(): void
    {
        $directory = $this->newDirectory();
        $store = new FileSessionStore($directory, $this->clock($now));
        $now = 1000;
        $id = bin2hex(random_bytes(16));

        self::assertNull($store->read($id));

        $store->write($id, ['user' => 42, 'nested' => ['a' => [1, 2, 3]]], 60);

        self::assertSame(['user' => 42, 'nested' => ['a' => [1, 2, 3]]], $store->read($id));

        $store->write($id, ['user' => 43], 60);

        self::assertSame(['user' => 43], $store->read($id));
        self::assertSame([$id . '.session'], $this->sessionFiles($directory));

        $store->destroy($id);

        self::assertNull($store->read($id));
        self::assertSame([], $this->sessionFiles($directory));
        $store->destroy($id);
    }

    #[Test]
    public function itCreatesPrivateDirectoryAndFiles(): void
    {
        $directory = $this->newDirectory();
        $store = new FileSessionStore($directory, $this->clock($now));
        $now = 1000;
        $id = bin2hex(random_bytes(16));

        $store->write($id, ['ok' => true], 60);

        $path = $directory . DIRECTORY_SEPARATOR . $id . '.session';
        self::assertFileExists($path);
        self::assertSame('0700', substr(sprintf('%o', fileperms($directory)), -4));
        self::assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
        self::assertSame([], $this->temporaryFiles($directory));
    }

    #[Test]
    public function itDestroysAllSessionsForUser(): void
    {
        $directory = $this->newDirectory();
        $now = 1000;
        $store = new FileSessionStore($directory, $this->clock($now));
        $store->write('s1', ['data' => ['auth.user_id' => 'u-1']], 60);
        $store->write('s2', ['data' => ['auth.user_id' => 'u-1']], 60);
        $store->write('s3', ['data' => ['auth.user_id' => 'u-2']], 60);
        $store->write('s4', ['data' => ['user' => 'u-1']], 60);
        file_put_contents($directory . DIRECTORY_SEPARATOR . 'corrupt.session', 'garbage');

        self::assertSame(2, $store->destroyForUser('u-1'));
        self::assertNull($store->read('s1'));
        self::assertNull($store->read('s2'));
        self::assertSame(['data' => ['auth.user_id' => 'u-2']], $store->read('s3'));
        self::assertSame(['data' => ['user' => 'u-1']], $store->read('s4'));
        self::assertSame(1, $store->destroyForUser('u-1', 'user'));
        self::assertNull($store->read('s4'));
        self::assertSame(0, $store->destroyForUser('u-1'));
        self::assertSame(0, $store->destroyForUser(''));
    }

    #[Test]
    public function itRejectsPathTraversalIds(): void
    {
        $directory = $this->newDirectory();
        $store = new FileSessionStore($directory, $this->clock($now));
        $now = 1000;

        self::assertNull($store->read('../../etc/passwd'));
        self::assertNull($store->read('..'));
        self::assertNull($store->read('bad/id'));
        self::assertNull($store->read("bad\0id"));

        foreach (['../evil', '..', 'a/b', 'a\\b', "bad\0"] as $id) {
            try {
                $store->write($id, ['x' => 1], 60);
                self::fail('Expected invalid session id exception');
            } catch (InvalidSessionException) {
                self::addToAssertionCount(1);
            }

            try {
                $store->destroy($id);
                self::fail('Expected invalid session id exception');
            } catch (InvalidSessionException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame([], $this->sessionFiles($directory));
    }

    #[Test]
    public function itHandlesCorruptedFilesAsMissing(): void
    {
        $directory = $this->newDirectory();
        $store = new FileSessionStore($directory, $this->clock($now));
        $now = 1000;
        $ids = [
            bin2hex(random_bytes(16)),
            bin2hex(random_bytes(16)),
            bin2hex(random_bytes(16)),
        ];

        file_put_contents($directory . DIRECTORY_SEPARATOR . $ids[0] . '.session', 'not-base64');
        file_put_contents($directory . DIRECTORY_SEPARATOR . $ids[1] . '.session', base64_encode('not-json'));
        file_put_contents(
            $directory . DIRECTORY_SEPARATOR . $ids[2] . '.session',
            SessionCodec::encode(['unexpected' => 'payload']),
        );

        foreach ($ids as $id) {
            self::assertNull($store->read($id));
            self::assertFileDoesNotExist($directory . DIRECTORY_SEPARATOR . $id . '.session');
        }
    }

    #[Test]
    public function itRejectsUnserializableData(): void
    {
        $directory = $this->newDirectory();
        $store = new FileSessionStore($directory, $this->clock($now));
        $now = 1000;

        $this->expectException(SessionStoreException::class);
        $store->write('valid-id', ['object' => new \stdClass()], 60);
    }

    #[Test]
    public function itTouchesMetadataWithoutRewritingPayload(): void
    {
        $now = 1000;
        $directory = $this->newDirectory();
        $store = new FileSessionStore($directory, $this->clock($now));
        $id = 'touch-id';

        $store->write($id, ['user' => 42, 'lastActivityAt' => 1000], 60);
        $path = $directory . DIRECTORY_SEPARATOR . $id . '.session';
        $before = file_get_contents($path);
        self::assertIsString($before);
        $inode = fileinode($path);
        self::assertIsInt($inode);
        $payloadBefore = substr($before, SessionCodec::ENVELOPE_HEADER_LENGTH);

        $now = 1100;

        self::assertTrue($store->touch($id, 60, 1100));

        $after = file_get_contents($path);
        self::assertIsString($after);
        self::assertSame($inode, fileinode($path));
        self::assertSame($payloadBefore, substr($after, SessionCodec::ENVELOPE_HEADER_LENGTH));
        self::assertNotSame(
            substr($before, 0, SessionCodec::ENVELOPE_HEADER_LENGTH),
            substr($after, 0, SessionCodec::ENVELOPE_HEADER_LENGTH),
        );
        $beforeTouchRead = $store->read($id);
        self::assertSame(['user' => 42, 'lastActivityAt' => 1100], $beforeTouchRead);

        $now = 1159;
        $afterTouchRead = $store->read($id);
        self::assertSame($beforeTouchRead, $afterTouchRead);

        $now = 1160;
        self::assertNull($store->read($id));
        self::assertFalse($store->touch('missing-id', 60, 1200));
    }

    #[Test]
    public function itExpiresSessionsByTtl(): void
    {
        $now = 1000;
        $store = new FileSessionStore($this->newDirectory(), $this->clock($now));
        $id = 'session-ttl';

        $store->write($id, ['value' => 'data'], 60);

        $now = 1059;

        self::assertSame(['value' => 'data'], $store->read($id));

        $now = 1060;

        self::assertNull($store->read($id));
        self::assertFileDoesNotExist($this->directories[0] . DIRECTORY_SEPARATOR . $id . '.session');
    }

    #[Test]
    public function itCollectsExpiredCorruptedAndOldFiles(): void
    {
        $now = 1000;
        $directory = $this->newDirectory();
        $store = new FileSessionStore($directory, $this->clock($now));

        $store->write('expired', ['a' => 1], 10);
        $store->write('active', ['a' => 2], 1000);
        file_put_contents($directory . DIRECTORY_SEPARATOR . 'corrupt.session', 'garbage');
        file_put_contents($directory . DIRECTORY_SEPARATOR . 'unrelated.txt', 'keep');

        $now = 1010;

        self::assertSame(2, $store->gc(500));
        self::assertFileDoesNotExist($directory . DIRECTORY_SEPARATOR . 'expired.session');
        self::assertFileDoesNotExist($directory . DIRECTORY_SEPARATOR . 'corrupt.session');
        self::assertFileExists($directory . DIRECTORY_SEPARATOR . 'active.session');
        self::assertFileExists($directory . DIRECTORY_SEPARATOR . 'unrelated.txt');

        $now = 2000;

        self::assertSame(1, $store->gc(500));
        self::assertFileDoesNotExist($directory . DIRECTORY_SEPARATOR . 'active.session');
    }

    #[Test]
    public function itReportsIoErrors(): void
    {
        $directory = $this->newDirectory();
        $store = new FileSessionStore($directory, $this->clock($now));
        $now = 1000;

        rmdir($directory);
        file_put_contents($directory, 'not a directory');

        try {
            $store->write('session-id', ['a' => 1], 60);
            self::fail('Expected store exception');
        } catch (SessionStoreException) {
            self::addToAssertionCount(1);
        }

        try {
            $store->gc(60);
            self::fail('Expected store exception');
        } catch (SessionStoreException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function itRejectsInvalidConstructorAndTtl(): void
    {
        try {
            new FileSessionStore('');
            self::fail('Expected invalid directory exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $store = new FileSessionStore($this->newDirectory(), $this->clock($now));
        $now = 1000;

        try {
            $store->write('valid-id', ['a' => 1], 0);
            self::fail('Expected invalid ttl exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $store->gc(-1);
            self::fail('Expected invalid gc exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function itValidatesIdLengthAndAllowedCharacters(): void
    {
        $directory = $this->newDirectory();
        $store = new FileSessionStore($directory, $this->clock($now));
        $now = 1000;
        $maxId = str_repeat('a', 128);
        $mixedId = 'Az09_-';

        $store->write($maxId, ['ok' => true], 60);
        self::assertSame(['ok' => true], $store->read($maxId));

        $store->write($mixedId, ['ok' => true], 60);
        self::assertSame(['ok' => true], $store->read($mixedId));

        self::assertNull($store->read(str_repeat('a', 129)));

        foreach ([str_repeat('a', 129), 'bad.id', 'bad id'] as $invalidId) {
            try {
                $store->write($invalidId, ['x' => 1], 60);
                self::fail('Expected invalid session id exception');
            } catch (InvalidSessionException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function newDirectory(): string
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'renesans-session-' . bin2hex(random_bytes(8));
        $this->directories[] = $directory;

        return $directory;
    }

    private function clock(mixed &$now): \Closure
    {
        return static function () use (&$now): int {
            return (int) $now;
        };
    }

    /**
     * @return list<string>
     */
    private function sessionFiles(string $directory): array
    {
        $entries = array_values(array_filter(
            scandir($directory) ?: [],
            static fn (string $entry): bool => str_ends_with($entry, '.session'),
        ));

        sort($entries);

        return $entries;
    }

    /**
     * @return list<string>
     */
    private function temporaryFiles(string $directory): array
    {
        return array_values(array_filter(
            scandir($directory) ?: [],
            static fn (string $entry): bool => str_starts_with($entry, '.tmp-'),
        ));
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            if (is_file($directory)) {
                @unlink($directory);
            }

            return;
        }

        @chmod($directory, 0700);
        $entries = scandir($directory) ?: [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $entry;

            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($directory);
    }
}
