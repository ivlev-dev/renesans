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
        file_put_contents(
            $cachePath,
            "<?php\nreturn ['format' => 1, 'sources' => [], 'payload' => " . var_export($payload, true) . "];\n",
        );

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('disallowed object');
        ConfigCache::load($cachePath);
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
        file_put_contents(
            $cachePath,
            "<?php\nreturn ['format' => 1, 'sources' => [], 'payload' => '***invalid***'];\n",
        );

        $this->expectException(ConfigException::class);
        ConfigCache::load($cachePath);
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
