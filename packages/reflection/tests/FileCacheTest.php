<?php

declare(strict_types=1);

namespace Renesans\Reflection\Tests;

require_once __DIR__ . '/Fixtures/autoload.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Reflection\ReflectionCache;
use Renesans\Reflection\Tests\Fixtures\ChildFixture;

final class FileCacheTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/renesans-reflection-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            $files = glob($this->dir . '/*');
            if ($files !== false) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            }
            @rmdir($this->dir);
        }
    }

    #[Test]
    public function itCreatesCacheDirectoryAndReusesFileCacheAcrossInstances(): void
    {
        self::assertDirectoryDoesNotExist($this->dir);

        $cache = new ReflectionCache($this->dir);
        self::assertSame($this->dir, $cache->getCacheDir());
        $metadata = $cache->class(ChildFixture::class);

        self::assertDirectoryExists($this->dir);
        $files = glob($this->dir . '/renesans_reflection_*.cache');
        self::assertIsArray($files);
        self::assertCount(1, $files);

        $content = file_get_contents($files[0]);
        self::assertIsString($content);
        self::assertStringNotContainsString('<?php', $content);

        $payload = unserialize($content, ['allowed_classes' => false]);
        self::assertIsArray($payload);
        self::assertSame(2, $payload['version']);
        self::assertSame(ChildFixture::class, $payload['metadata']['name']);
        self::assertSame(realpath(__DIR__ . '/Fixtures/Classes.php'), $payload['fileName']);
        self::assertIsInt($payload['fileMtime']);
        self::assertIsInt($payload['fileSize']);

        $second = new ReflectionCache($this->dir);
        self::assertTrue($second->hasClass(ChildFixture::class));
        self::assertTrue($second->hasClass('\\' . ChildFixture::class));
        self::assertFalse($second->hasClass('Renesans\\Reflection\\Tests\\Fixtures\\Unknown'));

        $fromFile = $second->class(ChildFixture::class);
        self::assertNotSame($metadata, $fromFile);
        self::assertEquals($metadata, $fromFile);
        self::assertSame($fromFile, $second->class(ChildFixture::class));

        self::assertSame('ChildFixture', $fromFile->shortName);
        self::assertNotNull($fromFile->getMethod('overriddenMethod'));
        self::assertNotNull($fromFile->getProperty('overridden'));
        self::assertSame($fromFile->getMethod('overriddenMethod'), $second->method(ChildFixture::class, 'overriddenMethod'));
    }

    #[Test]
    public function itClearsOnlyOwnCacheFilesAndForeignFilesSurvive(): void
    {
        mkdir($this->dir, 0775, true);
        $foreignText = $this->dir . '/foreign.txt';
        $foreignPhp = $this->dir . '/other.php';
        $foreignPrefixed = $this->dir . '/renesans_reflection_foreign.php';
        file_put_contents($foreignText, 'keep');
        file_put_contents($foreignPhp, '<?php return 1;');
        file_put_contents($foreignPrefixed, 'keep');

        $cache = new ReflectionCache($this->dir);
        $cache->class(ChildFixture::class);
        $cache->method(ChildFixture::class, 'interfaceMethod');

        $ownFiles = glob($this->dir . '/renesans_reflection_*.cache');
        self::assertIsArray($ownFiles);
        $ownFiles = array_values(array_filter(
            $ownFiles,
            static fn (string $file): bool => $file !== $foreignPrefixed,
        ));
        self::assertCount(1, $ownFiles);
        self::assertGreaterThan(0, $cache->getMemoryCount());

        $cache->clear();

        self::assertSame(0, $cache->getMemoryCount());
        self::assertFalse($cache->hasClass(ChildFixture::class));
        self::assertFileDoesNotExist($ownFiles[0]);
        self::assertFileExists($foreignText);
        self::assertFileExists($foreignPhp);
        self::assertFileExists($foreignPrefixed);
        self::assertSame('keep', file_get_contents($foreignText));
    }

    #[Test]
    public function itRebuildsCacheWhenSourceFileMtimeChanges(): void
    {
        mkdir($this->dir, 0775, true);
        $token = bin2hex(random_bytes(6));
        $namespace = 'Renesans\\Reflection\\Tests\\Dynamic';
        $shortName = 'DynamicFixture' . $token;
        $fqcn = $namespace . '\\' . $shortName;
        $source = $this->dir . '/source_' . $token . '.php';

        file_put_contents(
            $source,
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace " . $namespace . ";\n\nclass " . $shortName . "\n{\n    public int \$value = 1;\n}\n",
        );
        require_once $source;

        $cache = new ReflectionCache($this->dir);
        $metadata = $cache->class($fqcn);
        self::assertSame($fqcn, $metadata->name);

        $files = glob($this->dir . '/renesans_reflection_*.cache');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        $cacheFile = $files[0];

        $raw = file_get_contents($cacheFile);
        self::assertIsString($raw);
        $payload = unserialize($raw, ['allowed_classes' => false]);
        self::assertIsArray($payload);
        $storedMtime = $payload['fileMtime'];
        self::assertIsInt($storedMtime);

        $newMtime = $storedMtime + 100;
        touch($source, $newMtime);
        clearstatcache(true, $source);

        $reloaded = new ReflectionCache($this->dir);
        $rebuilt = $reloaded->class($fqcn);
        self::assertNotSame($metadata, $rebuilt);
        self::assertEquals($metadata, $rebuilt);

        $rewritten = file_get_contents($cacheFile);
        self::assertIsString($rewritten);
        $rewrittenPayload = unserialize($rewritten, ['allowed_classes' => false]);
        self::assertIsArray($rewrittenPayload);
        self::assertSame($newMtime, $rewrittenPayload['fileMtime']);
    }

    #[Test]
    public function itRebuildsCorruptedCacheFile(): void
    {
        $cache = new ReflectionCache($this->dir);
        $metadata = $cache->class(ChildFixture::class);

        $files = glob($this->dir . '/renesans_reflection_*.cache');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        file_put_contents($files[0], '<?php return "corrupted";');

        $second = new ReflectionCache($this->dir);
        $rebuilt = $second->class(ChildFixture::class);
        self::assertNotSame($metadata, $rebuilt);
        self::assertEquals($metadata, $rebuilt);

        $content = file_get_contents($files[0]);
        self::assertIsString($content);
        $payload = unserialize($content, ['allowed_classes' => false]);
        self::assertIsArray($payload);
        self::assertSame(2, $payload['version']);
    }

    #[Test]
    public function itWritesPrivatePermissionsAndIgnoresUntrustedSerializedObjects(): void
    {
        $cache = new ReflectionCache($this->dir);
        $cache->class(ChildFixture::class);

        self::assertSame(0700, fileperms($this->dir) & 0777);
        $files = glob($this->dir . '/renesans_reflection_*.cache');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        self::assertSame(0600, fileperms($files[0]) & 0777);

        $payload = unserialize((string) file_get_contents($files[0]), ['allowed_classes' => false]);
        self::assertIsArray($payload);
        $payload['extra'] = new \Renesans\Reflection\Tests\Fixtures\InjectionProbe();
        \Renesans\Reflection\Tests\Fixtures\InjectionProbe::$wakeups = 0;
        \Renesans\Reflection\Tests\Fixtures\InjectionProbe::$destructs = 0;
        file_put_contents($files[0], serialize($payload));
        gc_collect_cycles();
        \Renesans\Reflection\Tests\Fixtures\InjectionProbe::$wakeups = 0;
        \Renesans\Reflection\Tests\Fixtures\InjectionProbe::$destructs = 0;

        $reloaded = new ReflectionCache($this->dir);
        $rebuilt = $reloaded->class(ChildFixture::class);

        self::assertSame(0, \Renesans\Reflection\Tests\Fixtures\InjectionProbe::$wakeups);
        self::assertSame(0, \Renesans\Reflection\Tests\Fixtures\InjectionProbe::$destructs);
        self::assertSame(ChildFixture::class, $rebuilt->name);
        $rewritten = unserialize((string) file_get_contents($files[0]), ['allowed_classes' => false]);
        self::assertIsArray($rewritten);
        self::assertArrayNotHasKey('extra', $rewritten);
    }

    #[Test]
    public function itDegradesToMemoryWhenCacheDirectoryCannotBeCreated(): void
    {
        mkdir($this->dir, 0775, true);
        $blockingFile = $this->dir . '/not-a-dir';
        file_put_contents($blockingFile, 'block');

        $cache = new ReflectionCache($blockingFile);
        $metadata = $cache->class(ChildFixture::class);
        self::assertSame(ChildFixture::class, $metadata->name);
        self::assertSame($metadata, $cache->class(ChildFixture::class));
        self::assertFileExists($blockingFile);
    }
}
