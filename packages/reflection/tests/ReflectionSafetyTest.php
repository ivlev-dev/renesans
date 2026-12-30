<?php

declare(strict_types=1);

namespace Renesans\Reflection\Tests;

require_once __DIR__ . '/Fixtures/autoload.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Reflection\AttributeMetadata;
use Renesans\Reflection\ClassMetadata;
use Renesans\Reflection\Exception\MetadataException;
use Renesans\Reflection\Internal\ValueCodec;
use Renesans\Reflection\ParameterMetadata;
use Renesans\Reflection\ReflectionCache;
use Renesans\Reflection\Tests\Fixtures\ChildFixture;
use Renesans\Reflection\Tests\Fixtures\MarkerAttribute;
use Renesans\Reflection\Tests\Fixtures\PlainFixture;
use Renesans\Reflection\TypeMetadata;

final class ReflectionSafetyTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (\is_dir($path)) {
                foreach (\glob($path . '/*') ?: [] as $file) {
                    @\unlink($file);
                }
                @\rmdir($path);
            } elseif (\is_file($path)) {
                @\unlink($path);
            }
        }

        $this->paths = [];
    }

    #[Test]
    public function cacheRebuildsOnSameSizeSameSecondSourceChange(): void
    {
        $dir = \sys_get_temp_dir() . '/renesans-reflection-hash-' . \bin2hex(\random_bytes(6));
        $this->paths[] = $dir;
        \mkdir($dir, 0700, true);
        $token = \bin2hex(\random_bytes(4));
        $fqcn = 'Renesans\\Reflection\\Tests\\Hash' . $token . '\\Fixture' . $token;
        $short = 'Fixture' . $token;
        $source = $dir . '/source.php';
        $contents = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Renesans\\Reflection\\Tests\\Hash{$token};\n\nclass {$short}\n{\n    public int \$value = 1;\n}\n";
        \file_put_contents($source, $contents);
        require_once $source;

        $cache = new ReflectionCache($dir);
        $cache->class($fqcn);
        $files = \glob($dir . '/renesans_reflection_*.cache');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        $payload = \unserialize((string) \file_get_contents($files[0]), ['allowed_classes' => false]);
        self::assertIsArray($payload);
        $oldMtime = $payload['fileMtime'];
        $oldHash = $payload['fileHash'];
        self::assertIsString($oldHash);

        $newContents = \str_replace('= 1;', '= 2;', $contents);
        self::assertSame(\strlen($contents), \strlen($newContents));
        \file_put_contents($source, $newContents);
        \touch($source, $oldMtime);
        \clearstatcache(true, $source);

        $reloaded = new ReflectionCache($dir);
        $metadata = $reloaded->class($fqcn);
        self::assertSame($fqcn, $metadata->name);
        $rewritten = \unserialize((string) \file_get_contents($files[0]), ['allowed_classes' => false]);
        self::assertIsArray($rewritten);
        self::assertNotSame($oldHash, $rewritten['fileHash']);
        self::assertSame(\hash_file('sha256', $source), $rewritten['fileHash']);
    }

    #[Test]
    public function cacheRejectsEntryWithForeignKeyOrFileName(): void
    {
        $dir = \sys_get_temp_dir() . '/renesans-reflection-path-' . \bin2hex(\random_bytes(6));
        $this->paths[] = $dir;
        $cache = new ReflectionCache($dir);
        $cache->class(ChildFixture::class);
        $files = \glob($dir . '/renesans_reflection_*.cache');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        $payload = \unserialize((string) \file_get_contents($files[0]), ['allowed_classes' => false]);
        self::assertIsArray($payload);
        $payload['fileName'] = __FILE__;
        $payload['fileMtime'] = \filemtime(__FILE__);
        $payload['fileSize'] = \filesize(__FILE__);
        $payload['fileHash'] = \hash_file('sha256', __FILE__);
        \file_put_contents($files[0], \serialize($payload));

        $reloaded = new ReflectionCache($dir);
        $metadata = $reloaded->class(ChildFixture::class);
        self::assertSame(\realpath(__DIR__ . '/Fixtures/Classes.php'), $metadata->fileName);
        $rewritten = \unserialize((string) \file_get_contents($files[0]), ['allowed_classes' => false]);
        self::assertIsArray($rewritten);
        self::assertSame(\realpath(__DIR__ . '/Fixtures/Classes.php'), $rewritten['fileName']);
    }

    #[Test]
    public function valueCodecRejectsDeepAndCyclicValues(): void
    {
        $value = 'leaf';

        for ($i = 0; $i < 300; $i++) {
            $value = [$value];
        }

        try {
            ValueCodec::encode($value);
            self::fail('Expected depth rejection');
        } catch (MetadataException) {
            $this->addToAssertionCount(1);
        }

        $cyclic = [];
        $cyclic['self'] = &$cyclic;

        try {
            ValueCodec::encode($cyclic);
            self::fail('Expected cycle depth rejection');
        } catch (MetadataException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function attributeInstantiateRejectsNonAttributeClasses(): void
    {
        $metadata = new AttributeMetadata(PlainFixture::class);

        $this->expectException(MetadataException::class);
        $metadata->instantiate();
    }

    #[Test]
    public function metadataFromArrayValidatesTypesStrictly(): void
    {
        $cases = [
            static fn () => ClassMetadata::fromArray(['name' => 'X', 'shortName' => 'X', 'isFinal' => 'yes']),
            static fn () => ParameterMetadata::fromArray(['name' => 'x', 'position' => 'first']),
            static fn () => TypeMetadata::fromArray(['kind' => 'named', 'name' => 'int', 'isBuiltin' => 'yes']),
            static fn () => TypeMetadata::fromArray(['kind' => 'union', 'name' => 'int', 'members' => []]),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                $this->fail('Accepted invalid metadata payload');
            } catch (MetadataException) {
                $this->addToAssertionCount(1);
            }
        }

        $deep = ['kind' => 'named', 'name' => 'int'];
        for ($i = 0; $i < 300; $i++) {
            $deep = ['kind' => 'union', 'name' => null, 'members' => [$deep]];
        }

        try {
            TypeMetadata::fromArray($deep);
            $this->fail('Accepted deep type metadata');
        } catch (MetadataException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function sourceParserHandlesMultiPropertiesDefaultsAndDuplicateShortNames(): void
    {
        $dir = \sys_get_temp_dir() . '/renesans-reflection-source-' . \bin2hex(\random_bytes(6));
        $this->paths[] = $dir;
        \mkdir($dir, 0700, true);
        $token = \bin2hex(\random_bytes(4));
        $file = $dir . '/source.php';
        $code = <<<PHP
<?php

declare(strict_types=1);

namespace Renesans\\Reflection\\Tests\\First{$token};

class Duplicate{$token}
{
    public ?\\stdClass \$self, \$other;

    public function param(\\stdClass \$x = self::CONST): void
    {
    }

    public const CONST = 1;
}

namespace Renesans\\Reflection\\Tests\\Second{$token};

class Duplicate{$token}
{
    public self \$value;
}
PHP;
        \file_put_contents($file, $code);
        require_once $file;
        $first = 'Renesans\\Reflection\\Tests\\First' . $token . '\\Duplicate' . $token;
        $second = 'Renesans\\Reflection\\Tests\\Second' . $token . '\\Duplicate' . $token;
        $cache = new ReflectionCache();

        $firstMeta = $cache->class($first);
        self::assertSame('stdClass', $firstMeta->getProperty('other')?->type?->name);
        self::assertSame('stdClass', $firstMeta->getProperty('self')?->type?->name);
        self::assertSame('stdClass', $firstMeta->getMethod('param')?->parameters[0]->type?->name);

        $secondMeta = $cache->class($second);
        self::assertSame('self', $secondMeta->getProperty('value')?->type?->name);
    }
}
