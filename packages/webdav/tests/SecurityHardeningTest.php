<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Stream;
use Renesans\Http\Message\StreamFactory;
use Renesans\Http\Message\Uri;
use Renesans\WebDav\DavProperty;
use Renesans\WebDav\DavResource;
use Renesans\WebDav\DavServer;
use Renesans\WebDav\DavServerOptions;
use Renesans\WebDav\Exceptions\AccessDeniedException;
use Renesans\WebDav\Exceptions\PayloadTooLargeException;
use Renesans\WebDav\InMemoryPropertyStore;
use Renesans\WebDav\Internal\FileMutex;
use Renesans\WebDav\LocalDavBackend;
use Renesans\WebDav\PathNormalizer;
use Renesans\WebDav\PropertyName;
use Renesans\WebDav\PropertyStoreInterface;
use Renesans\WebDav\Tests\Support\InMemoryDavBackend;
use RuntimeException;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class SecurityHardeningTest extends TestCase
{
    private EventLoop $loop;

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        Loop::reset();
    }

    private function runLoop(float $timeoutSeconds = 2.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeoutSeconds * 1_000_000_000);

        while (!$this->loop->isIdle()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Event loop did not become idle in time');
            }

            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, \min(20_000_000, $deadline - $now))));
        }
    }

    #[Test]
    public function putUploadLimitRejectsDeclaredAndActualOversizedBodies(): void
    {
        $backend = new InMemoryDavBackend();
        $server = new DavServer($backend, options: new DavServerOptions(maxUploadBytes: 16));

        $declared = $server->handle(new ServerRequest(
            'PUT',
            new Uri('/file.txt'),
            ['Host' => 'localhost', 'Content-Length' => '17'],
            'small',
        ));
        self::assertSame(413, $declared->getStatusCode());

        $actual = $server->handle(new ServerRequest('PUT', new Uri('/file.txt'), ['Host' => 'localhost'], str_repeat('x', 17)));
        self::assertSame(413, $actual->getStatusCode());

        $ok = $server->handle(new ServerRequest('PUT', new Uri('/file.txt'), ['Host' => 'localhost'], str_repeat('x', 16)));
        self::assertSame(201, $ok->getStatusCode());
        self::assertSame(16, $backend->stat('/file.txt')?->contentLength);
    }

    #[Test]
    public function localBackendStreamsWritesAndEnforcesOptionalUploadLimit(): void
    {
        $root = \sys_get_temp_dir() . '/renesans-webdav-stream-' . \bin2hex(\random_bytes(6));
        $backend = new LocalDavBackend($root, maxUploadBytes: 1024);

        try {
            $stream = new class () implements StreamInterface {
                private int $position = 0;
                private string $data;

                public function __construct()
                {
                    $this->data = str_repeat('abcdefgh', 128);
                }

                public function __toString(): string
                {
                    return $this->getContents();
                }

                public function close(): void
                {
                }

                public function detach()
                {
                    return null;
                }

                public function getSize(): ?int
                {
                    return null;
                }

                public function tell(): int
                {
                    return $this->position;
                }

                public function eof(): bool
                {
                    return $this->position >= \strlen($this->data);
                }

                public function isSeekable(): bool
                {
                    return false;
                }

                public function seek(int $offset, int $whence = SEEK_SET): void
                {
                    throw new RuntimeException('not seekable');
                }

                public function rewind(): void
                {
                    throw new RuntimeException('not seekable');
                }

                public function isWritable(): bool
                {
                    return false;
                }

                public function write(string $string): int
                {
                    throw new RuntimeException('not writable');
                }

                public function isReadable(): bool
                {
                    return true;
                }

                public function read(int $length): string
                {
                    $chunk = \substr($this->data, $this->position, \min(97, $length));
                    $this->position += \strlen($chunk);

                    return $chunk;
                }

                public function getContents(): string
                {
                    throw new RuntimeException('getContents must not be used');
                }

                public function getMetadata(?string $key = null)
                {
                    return $key === null ? [] : null;
                }
            };

            $backend->write('/streamed.bin', $stream);
            self::assertSame(1024, $backend->stat('/streamed.bin')?->contentLength);
            self::assertSame(1024, \strlen((string) $backend->read('/streamed.bin')));

            try {
                $backend->write('/too-big.bin', (new StreamFactory())->createStream(str_repeat('z', 1025)));
                self::fail('Expected upload limit exception');
            } catch (PayloadTooLargeException) {
                $this->addToAssertionCount(1);
            }

            self::assertNull($backend->stat('/too-big.bin'));
        } finally {
            $this->removeDirectory($root);
        }
    }

    #[Test]
    public function etagIsMetadataBasedAndChangesWhenFileChanges(): void
    {
        $root = \sys_get_temp_dir() . '/renesans-webdav-etag-' . \bin2hex(\random_bytes(6));
        $backend = new LocalDavBackend($root);
        $streams = new StreamFactory();

        try {
            $backend->write('/file.txt', $streams->createStream('hello'));
            $first = $backend->stat('/file.txt');
            self::assertNotNull($first);
            self::assertNotSame(\md5('hello'), $first->etag);
            self::assertSame($first->etag, $backend->stat('/file.txt')?->etag);

            $backend->write('/file.txt', $streams->createStream('world'));
            $second = $backend->stat('/file.txt');
            self::assertNotNull($second);
            self::assertNotSame($first->etag, $second->etag);
        } finally {
            $this->removeDirectory($root);
        }
    }

    #[Test]
    public function symlinkParentAndReservedNamesAreRejectedAndHidden(): void
    {
        $root = \sys_get_temp_dir() . '/renesans-webdav-hard-' . \bin2hex(\random_bytes(6));
        $outside = \sys_get_temp_dir() . '/renesans-webdav-out-' . \bin2hex(\random_bytes(6));
        \mkdir($root, 0700, true);
        \mkdir($outside, 0700, true);
        \symlink($outside, $root . '/link');
        $backend = new LocalDavBackend($root);
        $streams = new StreamFactory();

        try {
            foreach ([
                fn () => $backend->write('/link/file.txt', $streams->createStream('x')),
                fn () => $backend->read('/link/file.txt'),
                fn () => $backend->delete('/link/file.txt'),
            ] as $operation) {
                try {
                    $operation();
                    self::fail('Expected symlink rejection');
                } catch (AccessDeniedException) {
                    $this->addToAssertionCount(1);
                }
            }

            $backend->write('/visible.txt', $streams->createStream('ok'));
            \file_put_contents($root . '/.renesans-write-recent', 'active');
            \file_put_contents($root . '/.renesans-transfer-stale', 'stale');
            \touch($root . '/.renesans-transfer-stale', \time() - 7200);

            $listed = \array_map(
                static fn (DavResource $resource): string => $resource->path,
                $backend->list('/'),
            );
            self::assertSame(['/visible.txt'], $listed);
            self::assertFalse(\is_file($root . '/.renesans-transfer-stale'));
            self::assertTrue(\is_file($root . '/.renesans-write-recent'));

            $server = new DavServer($backend);
            self::assertSame(404, $server->handle(new ServerRequest(
                'GET',
                new Uri('/.renesans-write-recent'),
                ['Host' => 'localhost'],
            ))->getStatusCode());
            self::assertSame(404, $server->handle(new ServerRequest(
                'PUT',
                new Uri('/.renesans-write-new'),
                ['Host' => 'localhost'],
                'x',
            ))->getStatusCode());
            self::assertSame(403, $server->handle(new ServerRequest(
                'COPY',
                new Uri('/visible.txt'),
                ['Host' => 'localhost', 'Destination' => '/.renesans-transfer-copy'],
            ))->getStatusCode());
        } finally {
            @\unlink($root . '/link');
            @\unlink($root . '/visible.txt');
            @\unlink($root . '/.renesans-write-recent');
            @\unlink($root . '/.renesans-transfer-stale');
            @\rmdir($root);
            foreach (\glob($outside . '/*') ?: [] as $file) {
                @\unlink($file);
            }
            @\rmdir($outside);
        }
    }

    #[Test]
    public function destinationHeaderValidatesSchemeHostAndEffectivePort(): void
    {
        $request = static fn (string $uri, array $headers = []): ServerRequest => new ServerRequest(
            'MOVE',
            new Uri($uri),
            $headers,
            '',
        );

        foreach ([
            $request('/tree', ['Destination' => 'http://example.com/x']),
            $request('https://example.com/tree', ['Host' => 'example.com', 'Destination' => 'http://example.com/x']),
            $request('https://example.com/tree', ['Host' => 'example.com', 'Destination' => 'https://example.com:8443/x']),
            $request('https://example.com:8443/tree', ['Host' => 'example.com:8443', 'Destination' => 'https://example.com/x']),
        ] as $case) {
            try {
                \Renesans\WebDav\Internal\HttpSupport::parseDestination($case, '');
                self::fail('Expected cross-server destination rejection');
            } catch (\Renesans\WebDav\DavException $exception) {
                self::assertSame(502, $exception->getStatus());
            }
        }

        self::assertSame('/x', \Renesans\WebDav\Internal\HttpSupport::parseDestination(
            $request('https://example.com:8443/tree', ['Host' => 'example.com:8443', 'Destination' => 'https://example.com:8443/x']),
            '',
        ));
        self::assertSame('/x', \Renesans\WebDav\Internal\HttpSupport::parseDestination(
            $request('http://example.com/tree', ['Host' => 'example.com', 'Destination' => 'http://example.com:80/x']),
            '',
        ));
    }

    #[Test]
    public function pathNormalizerRejectsBackslashAndControlCharacters(): void
    {
        foreach (['/a%5Cb', '/a%0Db', '/a%0Ab', '/a%7Fb', '/a%00b', '/a%2Fb', '/a%252Fb', '/a/%2e%2e/b'] as $path) {
            try {
                PathNormalizer::fromUriPath($path);
                self::fail('Expected invalid encoded path rejection: ' . $path);
            } catch (\Throwable) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            PathNormalizer::normalize("/a\\b");
            self::fail('Expected backslash rejection');
        } catch (\Throwable) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function propertyNameAndNamespaceRejectXmlInjection(): void
    {
        foreach (['x/><evil', 'a b', 'a:b', "a\0b", '<x>'] as $name) {
            try {
                new PropertyName('urn:test', $name);
                self::fail('Expected invalid property name rejection: ' . $name);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['urn:test"><x', 'urn:test x', "urn:\0test", 'urn:test&x'] as $namespace) {
            try {
                new PropertyName($namespace, 'title');
                self::fail('Expected invalid namespace rejection');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertSame('title', (new PropertyName('urn:test', 'title'))->name);
    }

    #[Test]
    public function fileMutexDefaultIsAbsoluteCwdIndependentAndHardened(): void
    {
        $base = \sys_get_temp_dir() . '/renesans-mutex-base-' . \bin2hex(\random_bytes(6));
        $cwdA = $base . '/a';
        $cwdB = $base . '/b';
        \mkdir($cwdA, 0700, true);
        \mkdir($cwdB, 0700, true);
        $previousEnv = \getenv('RENESANS_WEBDAV_LOCK_DIR');
        $previousCwd = \getcwd();
        \putenv('RENESANS_WEBDAV_LOCK_DIR=' . $base);

        try {
            \chdir($cwdA);
            $first = FileMutex::default();
            $firstScoped = FileMutex::default('app-one');
            \chdir($cwdB);
            $second = FileMutex::default();
            $secondScoped = FileMutex::default('app-one');

            self::assertSame($first->path(), $second->path());
            self::assertSame($firstScoped->path(), $secondScoped->path());
            self::assertNotSame($first->path(), FileMutex::default('app-two')->path());
            self::assertStringStartsWith($base . \DIRECTORY_SEPARATOR, $first->path());
            self::assertStringStartsWith(\DIRECTORY_SEPARATOR, $first->path());

            self::assertSame(1, $first->run(static fn (): int => 1));
            $directory = \dirname($first->path());
            \clearstatcache(true, $directory);
            \clearstatcache(true, $first->path());
            self::assertDirectoryExists($directory);
            self::assertFalse(\is_link($directory));
            self::assertSame(0700, \fileperms($directory) & 0777);
            self::assertSame(0600, \fileperms($first->path()) & 0777);
        } finally {
            if ($previousCwd !== false) {
                \chdir($previousCwd);
            }

            \putenv($previousEnv === false ? 'RENESANS_WEBDAV_LOCK_DIR' : 'RENESANS_WEBDAV_LOCK_DIR=' . $previousEnv);
            $this->removeDirectory($base);
        }

        $directory = \sys_get_temp_dir() . '/renesans-mutex-' . \bin2hex(\random_bytes(6));
        \mkdir($directory, 0700, true);
        $target = $directory . '/target';
        \file_put_contents($target, '');
        \symlink($target, $directory . '/link.lock');

        try {
            $mutex = new FileMutex($directory . '/link.lock');
            $mutex->run(static fn (): int => 1);
            self::fail('Expected symlink lock path rejection');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        } finally {
            @\unlink($directory . '/link.lock');
            @\unlink($target);
            @\rmdir($directory);
        }
    }

    #[Test]
    public function fileMutexDefaultSerializesProcessesFromDifferentWorkingDirectories(): void
    {
        $base = \sys_get_temp_dir() . '/renesans-mutex-proc-' . \bin2hex(\random_bytes(6));
        $cwdA = $base . '/a';
        $cwdB = $base . '/b';
        \mkdir($cwdA, 0700, true);
        \mkdir($cwdB, 0700, true);
        $counter = $base . '/counter.txt';
        \file_put_contents($counter, '0');
        $worker = $base . '/worker.php';
        $autoload = \dirname(__DIR__, 3) . '/vendor/autoload.php';
        $script = '<?php' . "\n"
            . 'declare(strict_types=1);' . "\n"
            . 'require ' . \var_export($autoload, true) . ';' . "\n"
            . '$cwd = (string) $argv[1];' . "\n"
            . '$counter = (string) $argv[2];' . "\n"
            . '$index = (string) $argv[3];' . "\n"
            . 'chdir($cwd);' . "\n"
            . '$ready = dirname($counter) . "/ready-" . $index;' . "\n"
            . 'if (@touch($ready) === false) { exit(2); }' . "\n"
            . '$deadline = microtime(true) + 10.0;' . "\n"
            . 'while (!is_file(dirname($counter) . "/go")) {' . "\n"
            . '    if (microtime(true) >= $deadline) { exit(2); }' . "\n"
            . '    usleep(1000);' . "\n"
            . '}' . "\n"
            . '$mutex = \\Renesans\\WebDav\\Internal\\FileMutex::default();' . "\n"
            . '$mutex->run(static function () use ($counter): void {' . "\n"
            . '    $value = (int) trim((string) file_get_contents($counter));' . "\n"
            . '    usleep(200000);' . "\n"
            . '    if (file_put_contents($counter, (string) ($value + 1)) === false) {' . "\n"
            . '        throw new RuntimeException("counter write failed");' . "\n"
            . '    }' . "\n"
            . '});' . "\n"
            . 'exit(0);' . "\n";
        \file_put_contents($worker, $script);
        $previousEnv = \getenv('RENESANS_WEBDAV_LOCK_DIR');
        \putenv('RENESANS_WEBDAV_LOCK_DIR=' . $base);
        $processes = [];

        try {
            foreach ([$cwdA, $cwdB] as $index => $cwd) {
                $descriptors = [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ];
                $pipes = [];
                $process = \proc_open([\PHP_BINARY, $worker, $cwd, $counter, (string) $index], $descriptors, $pipes);
                self::assertIsResource($process);
                \fclose($pipes[0]);
                $processes[] = ['process' => $process, 'pipes' => $pipes];
            }

            $deadline = \microtime(true) + 10.0;
            while (!\is_file($base . '/ready-0') || !\is_file($base . '/ready-1')) {
                if (\microtime(true) >= $deadline) {
                    self::fail('Concurrent mutex workers did not become ready');
                }
                \usleep(10000);
            }
            \touch($base . '/go');

            foreach ($processes as $entry) {
                $stdout = \stream_get_contents($entry['pipes'][1]);
                $stderr = \stream_get_contents($entry['pipes'][2]);
                \fclose($entry['pipes'][1]);
                \fclose($entry['pipes'][2]);
                $status = \proc_close($entry['process']);
                self::assertSame(0, $status, (string) $stdout . (string) $stderr);
            }

            self::assertSame('2', \trim((string) \file_get_contents($counter)));
        } finally {
            \putenv($previousEnv === false ? 'RENESANS_WEBDAV_LOCK_DIR' : 'RENESANS_WEBDAV_LOCK_DIR=' . $previousEnv);
            $this->removeDirectory($base);
        }
    }

    #[Test]
    public function fileMutexSerializesCoroutinesHoldingLockAcrossYield(): void
    {
        $path = \sys_get_temp_dir() . '/renesans-mutex-coroutine-' . \bin2hex(\random_bytes(6)) . '.lock';
        $mutex = new FileMutex($path);
        $events = [];
        $futures = [];

        for ($i = 0; $i < 2; $i++) {
            $futures[] = async(static function () use ($mutex, &$events, $i): void {
                $mutex->run(static function () use (&$events, $i): void {
                    $events[] = 'start-' . $i;
                    delay(0.02);
                    $events[] = 'end-' . $i;
                });
            });
        }

        $this->runLoop();
        \unlink($path);

        self::assertContains($events, [
            ['start-0', 'end-0', 'start-1', 'end-1'],
            ['start-1', 'end-1', 'start-0', 'end-0'],
        ]);
    }

    #[Test]
    public function writeLockCheckIsSerializedWithPut(): void
    {
        $inner = new InMemoryDavBackend();
        $inner->seedFile('/file.txt', 'old');
        $backend = new class ($inner) implements \Renesans\WebDav\DavBackendInterface {
            public bool $writeFinished = false;

            public function __construct(private readonly InMemoryDavBackend $inner)
            {
            }

            public function stat(string $path): ?DavResource
            {
                return $this->inner->stat($path);
            }

            public function list(string $path): array
            {
                return $this->inner->list($path);
            }

            public function read(string $path): StreamInterface
            {
                return $this->inner->read($path);
            }

            public function write(string $path, StreamInterface $content): void
            {
                delay(0.05);
                $this->inner->write($path, $content);
                $this->writeFinished = true;
            }

            public function createCollection(string $path): void
            {
                $this->inner->createCollection($path);
            }

            public function delete(string $path): void
            {
                $this->inner->delete($path);
            }

            public function copy(string $source, string $destination, bool $deep = true): void
            {
                $this->inner->copy($source, $destination, $deep);
            }

            public function move(string $source, string $destination): void
            {
                $this->inner->move($source, $destination);
            }
        };
        $server = new DavServer($backend);
        $putStatus = null;
        $lockStatus = null;
        $lockObservedWriteFinished = false;
        $lockBody = '<d:lockinfo xmlns:d="DAV:"><d:lockscope><d:exclusive/></d:lockscope>'
            . '<d:locktype><d:write/></d:locktype></d:lockinfo>';

        async(static function () use ($server, &$putStatus): void {
            $putStatus = $server->handle(new ServerRequest(
                'PUT',
                new Uri('/file.txt'),
                ['Host' => 'localhost'],
                'new',
            ))->getStatusCode();
        });

        async(static function () use ($server, $lockBody, &$lockStatus, &$lockObservedWriteFinished, $backend): void {
            delay(0.005);
            $response = $server->handle(new ServerRequest(
                'LOCK',
                new Uri('/file.txt'),
                ['Host' => 'localhost'],
                $lockBody,
            ));
            $lockStatus = $response->getStatusCode();
            $lockObservedWriteFinished = $backend->writeFinished;
        });

        $this->runLoop();

        self::assertSame(204, $putStatus);
        self::assertSame(200, $lockStatus);
        self::assertTrue($lockObservedWriteFinished);
    }

    #[Test]
    public function proppatchUpdatesAreSerializedAcrossCoroutines(): void
    {
        $backend = new InMemoryDavBackend();
        $backend->seedFile('/doc.txt', 'data');
        $inner = new InMemoryPropertyStore();
        $store = new class ($inner) implements PropertyStoreInterface {
            public function __construct(private readonly InMemoryPropertyStore $inner)
            {
            }

            public function get(string $path): array
            {
                delay(0.02);

                return $this->inner->get($path);
            }

            public function set(string $path, array $properties): void
            {
                $this->inner->set($path, $properties);
            }

            public function remove(string $path): void
            {
                $this->inner->remove($path);
            }
        };
        $server = new DavServer($backend, $store);
        $bodies = [
            '<d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:test"><d:set><d:prop><x:a>1</x:a></d:prop></d:set></d:propertyupdate>',
            '<d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:test"><d:set><d:prop><x:b>2</x:b></d:prop></d:set></d:propertyupdate>',
        ];
        $statuses = [];

        foreach ($bodies as $body) {
            async(static function () use ($server, $body, &$statuses): void {
                $statuses[] = $server->handle(new ServerRequest(
                    'PROPPATCH',
                    new Uri('/doc.txt'),
                    ['Host' => 'localhost'],
                    $body,
                ))->getStatusCode();
            });
        }

        $this->runLoop();

        self::assertSame([207, 207], $statuses);
        $names = \array_map(
            static fn (DavProperty $property): string => $property->name->name,
            $inner->get('/doc.txt'),
        );
        \sort($names);
        self::assertSame(['a', 'b'], $names);
    }

    private function removeDirectory(string $directory): void
    {
        if (!\is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }

            if ($item->isDir() && !$item->isLink()) {
                @\rmdir($item->getPathname());
                continue;
            }

            @\unlink($item->getPathname());
        }

        @\rmdir($directory);
    }
}
