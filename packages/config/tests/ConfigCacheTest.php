<?php

declare(strict_types=1);

namespace Renesans\Config\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Config\Config;
use Renesans\Config\ConfigCache;
use Renesans\Config\Env;
use Renesans\Config\Exception\ConfigException;

final class ConfigCacheTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $temporaryPaths = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryPaths as $path) {
            $this->removePath($path);
        }

        $this->temporaryPaths = [];
    }

    #[Test]
    public function itStoresAndLoadsConfigurationRoundTrip(): void
    {
        $directory = $this->createDirectory();
        $cachePath = $directory . '/storage/cache/config.php';
        $config = new Config([
            'app' => [
                'name' => 'renesans',
                'debug' => true,
                'version' => 2,
                'nullable' => null,
                'list' => ['zero', 'one'],
            ],
        ]);

        ConfigCache::store($config, $cachePath);

        self::assertFileExists($cachePath);
        self::assertTrue(ConfigCache::exists($cachePath));

        $loaded = ConfigCache::load($cachePath);

        self::assertSame($config->all(), $loaded->all());
        self::assertSame('renesans', $loaded->get('app.name'));
        self::assertTrue($loaded->get('app.debug'));
        self::assertNull($loaded->get('app.nullable'));
    }

    #[Test]
    public function itCompilesDirectoryWithEnvironmentAndDetectsStaleSources(): void
    {
        $directory = $this->createDirectory();
        $configDirectory = $directory . '/config';
        self::assertTrue(mkdir($configDirectory, 0777, true));
        $configFile = $configDirectory . '/app.php';
        file_put_contents($configFile, "<?php\nreturn ['name' => \$env?->get('APP_NAME', 'default'), 'debug' => true];\n");
        $cachePath = $directory . '/storage/cache/config.php';
        $env = new Env(['APP_NAME' => 'from-env']);

        ConfigCache::compile($configDirectory, $env, $cachePath);

        $loaded = ConfigCache::load($cachePath);
        self::assertSame('from-env', $loaded->get('app.name'));
        self::assertTrue($loaded->get('app.debug'));
        self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory));

        $fresh = ConfigCache::loadIfFresh($cachePath, $configDirectory);
        self::assertInstanceOf(Config::class, $fresh);
        self::assertSame('from-env', $fresh->get('app.name'));

        file_put_contents($configFile, "<?php\nreturn ['name' => 'changed', 'debug' => false];\n");

        self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory));
        self::assertNull(ConfigCache::loadIfFresh($cachePath, $configDirectory));

        ConfigCache::compile($configDirectory, $env, $cachePath);

        $reloaded = ConfigCache::load($cachePath);
        self::assertSame('changed', $reloaded->get('app.name'));
        self::assertFalse($reloaded->get('app.debug'));
    }

    #[Test]
    public function itDetectsNewConfigFilesAsStale(): void
    {
        $directory = $this->createDirectory();
        $configDirectory = $directory . '/config';
        self::assertTrue(mkdir($configDirectory, 0777, true));
        file_put_contents($configDirectory . '/app.php', "<?php\nreturn ['name' => 'app'];\n");
        $cachePath = $directory . '/storage/cache/config.php';

        ConfigCache::compile($configDirectory, null, $cachePath);
        self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory));

        file_put_contents($configDirectory . '/database.php', "<?php\nreturn ['default' => 'sqlite'];\n");

        self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory));
        self::assertNull(ConfigCache::loadIfFresh($cachePath, $configDirectory));
    }

    #[Test]
    public function itClearsCacheFile(): void
    {
        $directory = $this->createDirectory();
        $cachePath = $directory . '/storage/cache/config.php';

        self::assertFalse(ConfigCache::clear($cachePath));

        ConfigCache::store(new Config(['app' => ['name' => 'renesans']]), $cachePath);
        self::assertTrue(ConfigCache::exists($cachePath));
        self::assertTrue(ConfigCache::clear($cachePath));
        self::assertFalse(ConfigCache::exists($cachePath));
        self::assertFalse(ConfigCache::clear($cachePath));
    }

    #[Test]
    public function itRejectsClosuresWithClearError(): void
    {
        $directory = $this->createDirectory();
        $cachePath = $directory . '/storage/cache/config.php';
        $config = new Config([
            'app' => [
                'factory' => static fn (): string => 'not serializable',
            ],
        ]);

        try {
            ConfigCache::store($config, $cachePath);
            self::fail('Expected ConfigException');
        } catch (ConfigException $error) {
            self::assertStringContainsString("app.factory", $error->getMessage());
            self::assertStringContainsString('Closure', $error->getMessage());
            self::assertFileDoesNotExist($cachePath);
        }
    }

    #[Test]
    public function itRejectsResources(): void
    {
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);

        try {
            $config = new Config(['stream' => $stream]);
            $directory = $this->createDirectory();

            $this->expectException(ConfigException::class);
            ConfigCache::store($config, $directory . '/config.php');
        } finally {
            fclose($stream);
        }
    }

    #[Test]
    public function itWritesPrivatePermissionsForCacheDirectoryAndFile(): void
    {
        $directory = $this->createDirectory();
        $cachePath = $directory . '/storage/cache/config.php';

        ConfigCache::store(new Config(['app' => ['name' => 'renesans']]), $cachePath);

        self::assertSame(0600, fileperms($cachePath) & 0777);
        self::assertSame(0700, fileperms(dirname($cachePath)) & 0777);

        $contents = file_get_contents($cachePath);
        self::assertIsString($contents);
        self::assertStringStartsNotWith('<?php', $contents);
        self::assertStringNotContainsString('<?php', $contents);
        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $decoded['format']);
    }

    #[Test]
    public function itRejectsObjectsInsteadOfSerializingThem(): void
    {
        $directory = $this->createDirectory();
        $cachePath = $directory . '/storage/cache/config.php';

        try {
            ConfigCache::store(new Config([
                'app' => ['time' => new \DateTimeImmutable('2026-01-01')],
            ]), $cachePath);
            self::fail('Expected ConfigException');
        } catch (ConfigException $error) {
            self::assertStringContainsString('app.time', $error->getMessage());
            self::assertStringContainsString('object', $error->getMessage());
            self::assertFileDoesNotExist($cachePath);
        }
    }

    #[Test]
    public function itRejectsObjectPayloadsWhenLoadingCache(): void
    {
        $directory = $this->createDirectory();
        $cachePath = $directory . '/config.php';
        $payload = base64_encode(serialize(['app' => ['time' => new \DateTimeImmutable('2026-01-01')]]));
        $this->writeCacheFile($cachePath, [
            'format' => 2,
            'sources' => [],
            'payload' => $payload,
        ]);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('disallowed object');
        ConfigCache::load($cachePath);
    }

    #[Test]
    public function itRejectsCacheFilesWithInsecurePermissions(): void
    {
        $directory = $this->createDirectory();
        $configDirectory = $directory . '/config';
        self::assertTrue(mkdir($configDirectory, 0777, true));
        file_put_contents($configDirectory . '/app.php', "<?php\nreturn ['app' => 'x'];\n");
        $cachePath = $directory . '/storage/cache/config.php';

        ConfigCache::store(new Config(['app' => ['name' => 'renesans']]), $cachePath, [
            'app' => hash_file('sha256', $configDirectory . '/app.php') ?: '',
        ]);
        chmod($cachePath, 0644);
        clearstatcache(true, $cachePath);

        try {
            ConfigCache::load($cachePath);
            self::fail('Expected insecure permissions rejection');
        } catch (ConfigException $error) {
            self::assertStringContainsString('insecure permissions', $error->getMessage());
        }

        self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory));
        self::assertNull(ConfigCache::loadIfFresh($cachePath, $configDirectory));

        chmod($cachePath, 0600);
        self::assertSame('renesans', ConfigCache::load($cachePath)->get('app.name'));
    }

    #[Test]
    public function itRejectsSymlinkedCacheFiles(): void
    {
        $directory = $this->createDirectory();
        $realPath = $directory . '/real-cache.data';
        $linkPath = $directory . '/link-cache.php';

        ConfigCache::store(new Config(['app' => ['name' => 'renesans']]), $realPath);
        self::assertTrue(symlink($realPath, $linkPath));

        try {
            ConfigCache::load($linkPath);
            self::fail('Expected symlink rejection');
        } catch (ConfigException $error) {
            self::assertStringContainsString('symbolic link', $error->getMessage());
        }

        self::assertFalse(ConfigCache::isFresh($linkPath, $directory . '/config'));
        self::assertNull(ConfigCache::loadIfFresh($linkPath, $directory . '/config'));
    }

    #[Test]
    public function itRejectsCacheOwnedByAnotherUser(): void
    {
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        self::assertIsInt($uid);

        $method = new \ReflectionMethod(ConfigCache::class, 'assertTrustedCacheStat');

        try {
            $method->invoke(null, [
                'mode' => 0100600,
                'uid' => $uid + 1,
            ], '/tmp/foreign-config-cache.php');
            self::fail('Expected foreign owner rejection');
        } catch (ConfigException $error) {
            self::assertStringContainsString('not owned by the current user', $error->getMessage());
        }

        $method->invoke(null, [
            'mode' => 0100600,
            'uid' => $uid,
        ], '/tmp/own-config-cache.php');
        self::addToAssertionCount(1);
    }

    #[Test]
    public function ownerVerificationFailsClosedWithoutPosixUnlessExplicitlyOptedIn(): void
    {
        $method = new \ReflectionMethod(ConfigCache::class, 'resolveUserId');

        try {
            $method->invoke(null, false, false);
            self::fail('Expected missing ext-posix rejection');
        } catch (ConfigException $error) {
            self::assertStringContainsString('ext-posix', $error->getMessage());
            self::assertStringContainsString('allowInsecureMissingPosixFallback', $error->getMessage());
        }

        $fallback = $method->invoke(null, false, true);
        self::assertSame(getmyuid(), $fallback);

        if (function_exists('posix_geteuid')) {
            self::assertSame(posix_geteuid(), $method->invoke(null, true, false));
        }

        ConfigCache::allowInsecureMissingPosixFallback(true);
        $property = new \ReflectionProperty(ConfigCache::class, 'allowInsecureMissingPosixFallback');

        try {
            self::assertTrue($property->getValue());
        } finally {
            ConfigCache::allowInsecureMissingPosixFallback(false);
        }

        self::assertFalse($property->getValue());
    }

    #[Test]
    public function itNeverExecutesPhpPayloadInCacheFile(): void
    {
        $directory = $this->createDirectory();
        $cachePath = $directory . '/config.php';
        $marker = $directory . '/executed';
        $php = "<?php\nfile_put_contents("
            . var_export($marker, true)
            . ", 'executed');\nreturn ['format' => 2, 'sources' => [], 'payload' => ''];\n";
        file_put_contents($cachePath, $php);
        chmod($cachePath, 0600);

        try {
            ConfigCache::load($cachePath);
            self::fail('Expected non-JSON cache rejection');
        } catch (ConfigException $error) {
            self::assertStringContainsString('corrupted', $error->getMessage());
        }

        self::assertFileDoesNotExist($marker);
        self::assertFalse(ConfigCache::isFresh($cachePath, $directory . '/config'));
        self::assertNull(ConfigCache::loadIfFresh($cachePath, $directory . '/config'));
    }

    #[Test]
    public function itInvalidatesCacheWhenEnvFileChanges(): void
    {
        $directory = $this->createDirectory();
        $configDirectory = $directory . '/config';
        self::assertTrue(mkdir($configDirectory, 0777, true));
        file_put_contents($configDirectory . '/app.php', "<?php\nreturn ['name' => \$env?->get('APP_NAME', 'default')];\n");
        $envFile = $directory . '/.env';
        file_put_contents($envFile, "APP_NAME=first\n");
        $cachePath = $directory . '/storage/cache/config.php';

        ConfigCache::compile($configDirectory, new Env(['APP_NAME' => 'first']), $cachePath);
        self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory));
        self::assertNotNull(ConfigCache::loadIfFresh($cachePath, $configDirectory));

        file_put_contents($envFile, "APP_NAME=second\n");

        self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory));
        self::assertNull(ConfigCache::loadIfFresh($cachePath, $configDirectory));
    }

    #[Test]
    public function itThrowsForMissingCache(): void
    {
        $path = sys_get_temp_dir() . '/renesans-missing-cache-' . bin2hex(random_bytes(8)) . '.php';

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('not found');
        ConfigCache::load($path);
    }

    #[Test]
    public function itThrowsForCorruptedCache(): void
    {
        $directory = $this->createDirectory();
        $cachePath = $directory . '/config.php';
        $this->writeCacheFile($cachePath, [
            'format' => 2,
            'sources' => [],
            'payload' => '***invalid***',
        ]);

        $this->expectException(ConfigException::class);
        ConfigCache::load($cachePath);
    }

    #[Test]
    public function itIgnoresLegacyPhpCacheAndRebuilds(): void
    {
        $directory = $this->createDirectory();
        $configDirectory = $directory . '/config';
        self::assertTrue(mkdir($configDirectory, 0777, true));
        file_put_contents($configDirectory . '/app.php', "<?php\nreturn ['name' => 'legacy'];\n");
        $cachePath = $directory . '/storage/cache/config.php';

        self::assertTrue(mkdir(dirname($cachePath), 0700, true));
        file_put_contents(
            $cachePath,
            "<?php\nreturn ['format' => 1, 'sources' => [], 'payload' => " . var_export(base64_encode(serialize(['app' => ['name' => 'old']])), true) . "];\n",
        );
        chmod($cachePath, 0600);

        self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory));
        $stale = ConfigCache::loadIfFresh($cachePath, $configDirectory);
        self::assertNull($stale);

        try {
            ConfigCache::load($cachePath);
            self::fail('Expected legacy PHP cache to be rejected');
        } catch (ConfigException) {
            self::addToAssertionCount(1);
        }

        ConfigCache::compile($configDirectory, null, $cachePath);
        self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory));
        $loaded = ConfigCache::loadIfFresh($cachePath, $configDirectory);
        self::assertNotNull($loaded);
        self::assertSame('legacy', $loaded->get('app.name'));
    }

    #[Test]
    public function itBuildsDefaultCachePath(): void
    {
        self::assertSame(
            '/app/storage/cache/config.php',
            ConfigCache::defaultPath('/app/'),
        );
    }

    private function createDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/renesans-config-cache-' . bin2hex(random_bytes(8));

        if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
            self::fail('Unable to create temporary directory');
        }

        $this->temporaryPaths[] = $directory;

        return $directory;
    }

    /**
     * @param array<string, mixed> $envelope
     */
    private function writeCacheFile(string $cachePath, array $envelope): void
    {
        file_put_contents($cachePath, json_encode($envelope, JSON_THROW_ON_ERROR));
        chmod($cachePath, 0600);
    }

    private function removePath(string $path): void
    {
        if (is_dir($path)) {
            $entries = scandir($path);

            if ($entries !== false) {
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }

                    $this->removePath($path . '/' . $entry);
                }
            }

            @rmdir($path);

            return;
        }

        if (file_exists($path)) {
            @unlink($path);
        }
    }
}
