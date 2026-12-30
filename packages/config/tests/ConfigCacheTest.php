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
        self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory, null, $env));

        $fresh = ConfigCache::loadIfFresh($cachePath, $configDirectory, null, $env);
        self::assertInstanceOf(Config::class, $fresh);
        self::assertSame('from-env', $fresh->get('app.name'));

        file_put_contents($configFile, "<?php\nreturn ['name' => 'changed', 'debug' => false];\n");

        self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory, null, $env));
        self::assertNull(ConfigCache::loadIfFresh($cachePath, $configDirectory, null, $env));

        ConfigCache::compile($configDirectory, $env, $cachePath);

        $reloaded = ConfigCache::load($cachePath);
        self::assertSame('changed', $reloaded->get('app.name'));
        self::assertFalse($reloaded->get('app.debug'));
        self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory, null, new Env(['APP_NAME' => 'other'])));
        self::assertNull(ConfigCache::loadIfFresh($cachePath, $configDirectory, null, new Env(['APP_NAME' => 'other'])));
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

        $env = new Env(['APP_NAME' => 'first']);
        ConfigCache::compile($configDirectory, $env, $cachePath);
        self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory, null, $env));
        self::assertNotNull(ConfigCache::loadIfFresh($cachePath, $configDirectory, null, $env));

        file_put_contents($envFile, "APP_NAME=second\n");

        self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory, null, $env));
        self::assertNull(ConfigCache::loadIfFresh($cachePath, $configDirectory, null, $env));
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
            '/app/storage/cache/config.json',
            ConfigCache::defaultPath('/app/'),
        );
    }

    #[Test]
    public function itInvalidatesCacheWhenRuntimeEnvironmentChanges(): void
    {
        $directory = $this->createDirectory();
        $configDirectory = $directory . '/config';
        self::assertTrue(mkdir($configDirectory, 0777, true));
        file_put_contents($configDirectory . '/app.php', "<?php\nreturn ['name' => 'app'];\n");
        $cachePath = $directory . '/storage/cache/config.php';

        putenv('RENESANS_TEST_CACHE_ENV=first');
        $_ENV['RENESANS_TEST_CACHE_ENV'] = 'first';
        $_SERVER['RENESANS_TEST_CACHE_ENV'] = 'first';

        try {
            ConfigCache::compile($configDirectory, null, $cachePath);
            self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory));
            self::assertNotNull(ConfigCache::loadIfFresh($cachePath, $configDirectory));

            putenv('RENESANS_TEST_CACHE_ENV=second');
            $_ENV['RENESANS_TEST_CACHE_ENV'] = 'second';
            $_SERVER['RENESANS_TEST_CACHE_ENV'] = 'second';

            self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory));
            self::assertNull(ConfigCache::loadIfFresh($cachePath, $configDirectory));
        } finally {
            putenv('RENESANS_TEST_CACHE_ENV');
            unset($_ENV['RENESANS_TEST_CACHE_ENV'], $_SERVER['RENESANS_TEST_CACHE_ENV']);
        }
    }

    #[Test]
    public function itInvalidatesCacheWhenIncludedConfigFileChanges(): void
    {
        $directory = $this->createDirectory();
        $configDirectory = $directory . '/config';
        $sharedDirectory = $directory . '/shared';
        self::assertTrue(mkdir($configDirectory, 0777, true));
        self::assertTrue(mkdir($sharedDirectory, 0777, true));
        $sharedFile = $sharedDirectory . '/values.php';
        file_put_contents($sharedFile, "<?php\nreturn ['shared' => 'v1'];\n");
        file_put_contents(
            $configDirectory . '/app.php',
            "<?php\nreturn require dirname(__DIR__) . '/shared/values.php';\n",
        );
        $cachePath = $directory . '/storage/cache/config.php';

        ConfigCache::compile($configDirectory, null, $cachePath);
        self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory));
        self::assertSame('v1', ConfigCache::loadIfFresh($cachePath, $configDirectory)?->get('app.shared'));

        file_put_contents($sharedFile, "<?php\nreturn ['shared' => 'v2'];\n");

        self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory));
        self::assertNull(ConfigCache::loadIfFresh($cachePath, $configDirectory));
    }

    #[Test]
    public function itInvalidatesCacheWhenNestedConfigFileChanges(): void
    {
        $directory = $this->createDirectory();
        $configDirectory = $directory . '/config';
        $nestedDirectory = $configDirectory . '/shared';
        self::assertTrue(mkdir($nestedDirectory, 0777, true));
        $nestedFile = $nestedDirectory . '/values.php';
        file_put_contents($nestedFile, "<?php\nreturn ['shared' => 'v1'];\n");
        file_put_contents(
            $configDirectory . '/app.php',
            "<?php\nreturn require __DIR__ . '/shared/values.php';\n",
        );
        $cachePath = $directory . '/storage/cache/config.php';

        ConfigCache::compile($configDirectory, null, $cachePath);
        self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory));

        file_put_contents($nestedFile, "<?php\nreturn ['shared' => 'v2'];\n");

        self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory));
    }

    #[Test]
    public function itRejectsSymlinkAncestorsAndPublicRootPaths(): void
    {
        $directory = $this->createDirectory();
        $realDirectory = $directory . '/real';
        self::assertTrue(mkdir($realDirectory, 0700, true));
        $link = $directory . '/link';
        self::assertTrue(symlink($realDirectory, $link));

        try {
            ConfigCache::store(new Config(['app' => ['name' => 'x']]), $link . '/storage/cache/config.php');
            self::fail('Expected symlink ancestor rejection');
        } catch (ConfigException $error) {
            self::assertStringContainsString('symbolic link', $error->getMessage());
        } finally {
            @unlink($link);
        }

        try {
            ConfigCache::store(new Config(['app' => ['name' => 'x']]), $directory . '/public/storage/cache/config.php');
            self::fail('Expected public root rejection');
        } catch (ConfigException $error) {
            self::assertStringContainsString('public', $error->getMessage());
        }

        self::assertFileDoesNotExist($directory . '/public/storage/cache/config.php');
    }

    #[Test]
    public function itKeepsFreshCacheAcrossCliAndWebIrrelevantGlobalsAndInvalidatesRelevantEnv(): void
    {
        $directory = $this->createDirectory();
        $configDirectory = $directory . '/config';
        self::assertTrue(mkdir($configDirectory, 0777, true));
        file_put_contents(
            $configDirectory . '/app.php',
            "<?php\nreturn [\n"
            . "    'env' => \$env?->get('APP_ENV', 'default'),\n"
            . "    'feature' => \$env?->get('RENESANS_TEST_CACHE_VALUE', 'none'),\n"
            . "];\n",
        );
        $cachePath = $directory . '/storage/cache/config.php';
        $keys = [
            'APP_ENV',
            'APP_NAME',
            'RENESANS_TEST_CACHE_VALUE',
            'HTTP_HOST',
            'REQUEST_URI',
            'PATH',
            'SHELL',
            'REMOTE_ADDR',
            'TERM',
            'UNRELATED_VAR',
        ];
        $snapshot = $this->snapshotEnvironment($keys);

        try {
            $this->applyEnvironment([
                'APP_ENV' => 'production',
                'APP_NAME' => 'Demo',
                'RENESANS_TEST_CACHE_VALUE' => 'value-1',
                'HTTP_HOST' => 'cli.local',
                'REQUEST_URI' => '/bin/console',
                'PATH' => '/usr/bin',
                'SHELL' => '/bin/bash',
                'REMOTE_ADDR' => '127.0.0.1',
                'TERM' => 'xterm',
                'UNRELATED_VAR' => 'cli',
            ]);
            $cliEnv = Env::fromGlobals();
            ConfigCache::compile($configDirectory, $cliEnv, $cachePath);
            self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory, null, $cliEnv));

            $this->applyEnvironment([
                'HTTP_HOST' => 'api.example.com',
                'REQUEST_URI' => '/api/items?x=1',
                'PATH' => '/usr/local/bin',
                'SHELL' => '/bin/sh',
                'REMOTE_ADDR' => '10.0.0.1',
                'TERM' => 'dumb',
                'UNRELATED_VAR' => 'web',
            ]);

            self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory));
            $fresh = ConfigCache::loadIfFresh($cachePath, $configDirectory);
            self::assertNotNull($fresh);
            self::assertSame('production', $fresh->get('app.env'));
            self::assertSame('value-1', $fresh->get('app.feature'));

            $this->applyEnvironment(['RENESANS_TEST_CACHE_VALUE' => 'value-2']);
            self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory));
            self::assertNull(ConfigCache::loadIfFresh($cachePath, $configDirectory));

            $this->applyEnvironment(['RENESANS_TEST_CACHE_VALUE' => 'value-1']);
            self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory));

            $envCli = new Env([
                'APP_ENV' => 'production',
                'APP_NAME' => 'Demo',
                'RENESANS_TEST_CACHE_VALUE' => 'value-1',
                'PATH' => '/usr/bin',
                'SHELL' => '/bin/bash',
                'HTTP_HOST' => 'cli.local',
                'UNRELATED_VAR' => 'cli',
            ]);
            ConfigCache::compile($configDirectory, $envCli, $cachePath);

            $envWeb = new Env([
                'APP_ENV' => 'production',
                'APP_NAME' => 'Demo',
                'RENESANS_TEST_CACHE_VALUE' => 'value-1',
                'PATH' => '/usr/local/bin',
                'SHELL' => '/bin/zsh',
                'HTTP_HOST' => 'web.example',
                'UNRELATED_VAR' => 'web',
            ]);
            self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory, null, $envWeb));
            self::assertNotNull(ConfigCache::loadIfFresh($cachePath, $configDirectory, null, $envWeb));

            $envDevelopment = new Env([
                'APP_ENV' => 'development',
                'APP_NAME' => 'Demo',
                'RENESANS_TEST_CACHE_VALUE' => 'value-1',
            ]);
            self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory, null, $envDevelopment));
            self::assertNull(ConfigCache::loadIfFresh($cachePath, $configDirectory, null, $envDevelopment));
        } finally {
            $this->restoreEnvironment($snapshot);
        }
    }

    #[Test]
    public function productionAndDevelopmentCachesDoNotMix(): void
    {
        $directory = $this->createDirectory();
        $configDirectory = $directory . '/config';
        self::assertTrue(mkdir($configDirectory, 0777, true));
        file_put_contents(
            $configDirectory . '/app.php',
            "<?php\nreturn ['env' => \$env?->get('APP_ENV', 'production'), 'debug' => \$env?->bool('APP_DEBUG', false)];\n",
        );
        $cachePath = $directory . '/storage/cache/config.php';
        $production = new Env(['APP_ENV' => 'production', 'APP_DEBUG' => '0']);
        $development = new Env(['APP_ENV' => 'development', 'APP_DEBUG' => '1']);

        ConfigCache::compile($configDirectory, $production, $cachePath);
        self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory, null, $production));
        self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory, null, $development));
        self::assertNull(ConfigCache::loadIfFresh($cachePath, $configDirectory, null, $development));
        self::assertSame('production', ConfigCache::loadIfFresh($cachePath, $configDirectory, null, $production)?->get('app.env'));

        ConfigCache::compile($configDirectory, $development, $cachePath);
        self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory, null, $development));
        self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory, null, $production));
        self::assertNull(ConfigCache::loadIfFresh($cachePath, $configDirectory, null, $production));
        $loadedDevelopment = ConfigCache::loadIfFresh($cachePath, $configDirectory, null, $development);
        self::assertInstanceOf(Config::class, $loadedDevelopment);
        self::assertSame('development', $loadedDevelopment->get('app.env'));
    }

    #[Test]
    public function itTracksDynamicallyRequestedEnvironmentKeys(): void
    {
        $directory = $this->createDirectory();
        $configDirectory = $directory . '/config';
        self::assertTrue(mkdir($configDirectory, 0777, true));
        file_put_contents(
            $configDirectory . '/app.php',
            "<?php\n\$key = 'CUSTOM_DYNAMIC_KEY';\nreturn ['value' => \$env?->get(\$key, 'default')];\n",
        );
        $cachePath = $directory . '/storage/cache/config.php';
        $first = new Env(['CUSTOM_DYNAMIC_KEY' => 'one']);
        $same = new Env(['CUSTOM_DYNAMIC_KEY' => 'one', 'UNRELATED_VALUE' => 'a']);
        $changed = new Env(['CUSTOM_DYNAMIC_KEY' => 'two']);
        $unrelated = new Env(['CUSTOM_DYNAMIC_KEY' => 'one', 'UNRELATED_VALUE' => 'b']);

        ConfigCache::compile($configDirectory, $first, $cachePath);

        self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory, null, $same));
        self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory, null, $unrelated));
        self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory, null, $changed));
        self::assertNull(ConfigCache::loadIfFresh($cachePath, $configDirectory, null, $changed));
    }

    #[Test]
    public function itInvalidatesCacheOnEnvLocalContentAndFileMtimeChanges(): void
    {
        $directory = $this->createDirectory();
        $configDirectory = $directory . '/config';
        self::assertTrue(mkdir($configDirectory, 0777, true));
        $configFile = $configDirectory . '/app.php';
        file_put_contents($configFile, "<?php\nreturn ['value' => 'x'];\n");
        $envLocal = $directory . '/.env.local';
        file_put_contents($envLocal, "LOCAL_SETTING=one\n");
        $cachePath = $directory . '/storage/cache/config.php';

        ConfigCache::compile($configDirectory, null, $cachePath);
        self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory));

        $mtime = (int) filemtime($envLocal);
        touch($envLocal, $mtime + 5);
        clearstatcache(true, $envLocal);

        self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory));
        self::assertNull(ConfigCache::loadIfFresh($cachePath, $configDirectory));

        ConfigCache::compile($configDirectory, null, $cachePath);
        self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory));

        $mtime = (int) filemtime($envLocal);
        file_put_contents($envLocal, "LOCAL_SETTING=two\n");
        touch($envLocal, $mtime);
        clearstatcache(true, $envLocal);

        self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory));

        ConfigCache::compile($configDirectory, null, $cachePath);
        self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory));

        $configMtime = (int) filemtime($configFile);
        touch($configFile, $configMtime + 5);
        clearstatcache(true, $configFile);

        self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory));
    }

    #[Test]
    public function itLoadsLegacyFormatTwoCacheButTreatsOldFingerprintAsStale(): void
    {
        $directory = $this->createDirectory();
        $configDirectory = $directory . '/config';
        self::assertTrue(mkdir($configDirectory, 0777, true));
        $configFile = $configDirectory . '/app.php';
        file_put_contents($configFile, "<?php\nreturn ['name' => 'new'];\n");
        $cachePath = $directory . '/storage/cache/config.php';
        self::assertTrue(mkdir(dirname($cachePath), 0700, true));
        $configHash = hash_file('sha256', $configFile);
        self::assertIsString($configHash);
        $this->writeCacheFile($cachePath, [
            'format' => 2,
            'generated_at' => time(),
            'sources' => [
                'app' => $configHash,
                '@env' => hash('sha256', serialize(['PATH' => '/usr/bin', 'SHELL' => '/bin/bash'])),
            ],
            'payload' => base64_encode(serialize(['app' => ['name' => 'legacy-v2']])),
        ]);
        chmod(dirname($cachePath), 0700);

        self::assertSame('legacy-v2', ConfigCache::load($cachePath)->get('app.name'));
        self::assertFalse(ConfigCache::isFresh($cachePath, $configDirectory));
        self::assertNull(ConfigCache::loadIfFresh($cachePath, $configDirectory));

        ConfigCache::compile($configDirectory, null, $cachePath);

        self::assertTrue(ConfigCache::isFresh($cachePath, $configDirectory));
        $loaded = ConfigCache::loadIfFresh($cachePath, $configDirectory);
        self::assertInstanceOf(Config::class, $loaded);
        self::assertSame('new', $loaded->get('app.name'));
        $raw = file_get_contents($cachePath);
        self::assertIsString($raw);
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame(2, $decoded['format']);
        self::assertIsArray($decoded['sources']);
        self::assertArrayHasKey('@env', $decoded['sources']);
        self::assertArrayHasKey('@env_keys', $decoded['sources']);
        self::assertArrayHasKey('@env_all', $decoded['sources']);
    }

    /**
     * @param list<string> $keys
     * @return array{env: array<string, mixed>, server: array<string, mixed>, getenv: array<string, string|false>}
     */
    private function snapshotEnvironment(array $keys): array
    {
        $getenv = [];

        foreach ($keys as $key) {
            $getenv[$key] = getenv($key);
        }

        return [
            'env' => $_ENV,
            'server' => $_SERVER,
            'getenv' => $getenv,
        ];
    }

    /**
     * @param array<string, string> $values
     */
    private function applyEnvironment(array $values): void
    {
        foreach ($values as $key => $value) {
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            putenv($key . '=' . $value);
        }
    }

    /**
     * @param array{env: array<string, mixed>, server: array<string, mixed>, getenv: array<string, string|false>} $snapshot
     */
    private function restoreEnvironment(array $snapshot): void
    {
        $_ENV = $snapshot['env'];
        $_SERVER = $snapshot['server'];

        foreach ($snapshot['getenv'] as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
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
