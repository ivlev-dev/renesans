<?php

declare(strict_types=1);

namespace Renesans\Config\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Config\Exception\ConfigException;

final class ConfigTest extends TestCase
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
    public function itConstructsAndReturnsAllValues(): void
    {
        $config = new Config([
            'app' => [
                'name' => 'renesans',
                'meta' => [
                    'debug' => true,
                ],
            ],
        ]);

        self::assertSame([
            'app' => [
                'name' => 'renesans',
                'meta' => [
                    'debug' => true,
                ],
            ],
        ], $config->all());
    }

    #[Test]
    public function itCreatesFromArray(): void
    {
        $config = Config::fromArray(['http' => ['port' => 8080]]);

        self::assertSame(8080, $config->get('http.port'));
        self::assertSame(['http' => ['port' => 8080]], $config->get(''));
    }

    #[Test]
    public function itGetsNestedValuesWithDotNotation(): void
    {
        $config = new Config([
            'app' => ['name' => 'renesans', 'nested' => ['deep' => ['value' => 42]]],
            'list' => ['zero', 'one', 'two'],
        ]);

        self::assertSame('renesans', $config->get('app.name'));
        self::assertSame(42, $config->get('app.nested.deep.value'));
        self::assertSame('one', $config->get('list.1'));
        self::assertSame('default', $config->get('missing.key', 'default'));
        self::assertNull($config->get('missing.key'));
        self::assertSame('renesans', $config->get('app.name.extra', 'renesans'));
    }

    #[Test]
    public function itPrefersExactTopLevelKeyOverSegments(): void
    {
        $config = new Config([
            'a.b' => 'exact',
            'a' => ['b' => 'nested'],
            'outer' => ['x.y' => 'inner-exact', 'x' => ['y' => 'inner-nested']],
        ]);

        self::assertSame('exact', $config->get('a.b'));
        self::assertSame('inner-exact', $config->get('outer.x.y'));
        self::assertTrue($config->has('a.b'));
        self::assertTrue($config->has('outer.x.y'));
    }

    #[Test]
    public function itChecksExistence(): void
    {
        $config = new Config([
            'app' => ['name' => 'renesans'],
            'nullable' => null,
            'empty' => [],
        ]);

        self::assertTrue($config->has('app'));
        self::assertTrue($config->has('app.name'));
        self::assertTrue($config->has('nullable'));
        self::assertFalse($config->has('app.unknown'));
        self::assertFalse($config->has('missing'));
        self::assertFalse($config->has('app.name.deeper'));
    }

    #[Test]
    public function itSetsValuesWithDotNotationCreatingIntermediateArrays(): void
    {
        $config = new Config();
        $config->set('app.name', 'renesans');
        $config->set('app.nested.port', 9000);
        $config->set('top', 'value');

        self::assertSame([
            'app' => [
                'name' => 'renesans',
                'nested' => ['port' => 9000],
            ],
            'top' => 'value',
        ], $config->all());
    }

    #[Test]
    public function itOverwritesScalarIntermediateWhenSettingNestedKey(): void
    {
        $config = new Config(['app' => 'scalar']);
        $config->set('app.name', 'renesans');

        self::assertSame(['app' => ['name' => 'renesans']], $config->all());
    }

    #[Test]
    public function itThrowsWhenSettingEmptyKey(): void
    {
        $config = new Config();

        $this->expectException(ConfigException::class);
        $config->set('', 'value');
    }

    #[Test]
    public function itCreatesImmutableCopyWithWith(): void
    {
        $original = new Config(['app' => ['name' => 'original']]);
        $copy = $original->with('app.name', 'copy');
        $copy->set('app.extra', true);

        self::assertSame('original', $original->get('app.name'));
        self::assertFalse($original->has('app.extra'));
        self::assertSame('copy', $copy->get('app.name'));
        self::assertTrue($copy->get('app.extra'));
    }

    #[Test]
    public function itLoadsFromFileAndExposesEnvVariable(): void
    {
        $path = $this->createFile('config.php', <<<'PHP'
<?php
return [
    'name' => $env !== null ? $env->get('APP_NAME') : 'none',
    'port' => 8080,
];
PHP);

        $env = new Env(['APP_NAME' => 'from-env']);
        $config = Config::fromFile($path, $env);

        self::assertSame(['name' => 'from-env', 'port' => 8080], $config->all());

        $withoutEnv = Config::fromFile($path);
        self::assertSame('none', $withoutEnv->get('name'));
    }

    #[Test]
    public function itThrowsWhenFileMissing(): void
    {
        $this->expectException(ConfigException::class);
        Config::fromFile(sys_get_temp_dir() . '/renesans-missing-' . bin2hex(random_bytes(8)) . '.php');
    }

    #[Test]
    public function itThrowsWhenFileDoesNotReturnArray(): void
    {
        $path = $this->createFile('invalid.php', "<?php\nreturn 'not-an-array';\n");

        $this->expectException(ConfigException::class);
        Config::fromFile($path);
    }

    #[Test]
    public function itLoadsDirectoryRecursivelyAndSortedWithEnv(): void
    {
        $directory = $this->createDirectory();
        $this->writeFile($directory . '/b.php', "<?php\nreturn ['value' => 'b', 'env' => \$env?->get('X')];\n");
        $this->writeFile($directory . '/a.php', "<?php\nreturn ['value' => 'a'];\n");
        $this->writeFile($directory . '/ignored.txt', "not php");
        $sub = $directory . '/sub';
        mkdir($sub);
        $this->writeFile($sub . '/nested.php', "<?php\nreturn ['value' => 'nested'];\n");

        $config = Config::fromDirectory($directory, new Env(['X' => 'yes']));

        self::assertSame(['a', 'b'], array_keys($config->all()));
        self::assertSame('a', $config->get('a.value'));
        self::assertSame('b', $config->get('b.value'));
        self::assertSame('yes', $config->get('b.env'));
        self::assertFalse($config->has('sub'));
        self::assertFalse($config->has('ignored'));
    }

    #[Test]
    public function itThrowsWhenDirectoryMissing(): void
    {
        $this->expectException(ConfigException::class);
        Config::fromDirectory(sys_get_temp_dir() . '/renesans-missing-dir-' . bin2hex(random_bytes(8)));
    }

    #[Test]
    public function itThrowsWhenDirectoryFileDoesNotReturnArray(): void
    {
        $directory = $this->createDirectory();
        $this->writeFile($directory . '/bad.php', "<?php\nreturn 123;\n");

        $this->expectException(ConfigException::class);
        Config::fromDirectory($directory);
    }

    private function createDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/renesans-config-' . bin2hex(random_bytes(8));

        if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
            self::fail('Unable to create temporary directory');
        }

        $this->temporaryPaths[] = $directory;

        return $directory;
    }

    private function createFile(string $name, string $contents): string
    {
        $directory = $this->createDirectory();
        $path = $directory . '/' . $name;
        $this->writeFile($path, $contents);

        return $path;
    }

    private function writeFile(string $path, string $contents): void
    {
        file_put_contents($path, $contents);
        $this->temporaryPaths[] = $path;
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
