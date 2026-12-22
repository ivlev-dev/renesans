<?php

declare(strict_types=1);

namespace Renesans\Translation\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Translation\Catalogs\ArrayCatalog;
use Renesans\Translation\Catalogs\JsonFileCatalog;
use Renesans\Translation\Catalogs\PhpFileCatalog;
use Renesans\Translation\InvalidCatalogException;

final class CatalogsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/renesans-translation-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            foreach (glob($this->dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->dir);
        }
    }

    #[Test]
    public function itLooksUpNestedAndDirectKeysInArrayCatalog(): void
    {
        $catalog = new ArrayCatalog([
            'en' => [
                'home' => ['title' => 'Home'],
                'literal.dot' => 'Direct',
                'empty' => '',
            ],
        ]);

        self::assertSame('Home', $catalog->get('en', 'home.title'));
        self::assertSame('Direct', $catalog->get('en', 'literal.dot'));
        self::assertSame('', $catalog->get('en', 'empty'));
        self::assertTrue($catalog->has('en', 'empty'));
        self::assertNull($catalog->get('en', 'home'));
        self::assertNull($catalog->get('en', 'home.missing'));
        self::assertNull($catalog->get('de', 'home.title'));
        self::assertFalse($catalog->has('de', 'home.title'));
        self::assertSame(['en'], $catalog->locales());

        $catalog->set('de', ['home' => ['title' => 'Start']]);
        self::assertSame('Start', $catalog->get('de', 'home.title'));
        self::assertSame(['en', 'de'], $catalog->locales());
    }

    #[Test]
    public function itRejectsInvalidArrayCatalogValues(): void
    {
        $invalid = [
            ['en' => ['a' => 123]],
            ['en' => [1 => 'value']],
            ['en' => ['a' => null]],
            ['en' => ['a', 'b']],
            ['en' => ['nested' => ['bad' => true]]],
            ['en' => ['ok' => 'x', 'bad' => new \stdClass()]],
        ];

        foreach ($invalid as $catalogs) {
            try {
                (new \ReflectionClass(ArrayCatalog::class))->newInstanceArgs([$catalogs]);
                self::fail('Invalid catalog must fail');
            } catch (InvalidCatalogException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function itLoadsJsonCatalogsLazilyAndValidatesThem(): void
    {
        file_put_contents($this->dir . '/en.json', json_encode([
            'home' => ['title' => 'Home'],
            'flat.key' => 'Flat',
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->dir . '/ru.json', json_encode(['home' => ['title' => 'Дом']], JSON_THROW_ON_ERROR));
        file_put_contents($this->dir . '/notes.txt', 'ignore');

        $catalog = new JsonFileCatalog($this->dir);
        self::assertSame(['en', 'ru'], $catalog->locales());
        self::assertSame('Home', $catalog->get('en', 'home.title'));
        self::assertSame('Flat', $catalog->get('en', 'flat.key'));
        self::assertSame('Дом', $catalog->get('ru', 'home.title'));
        self::assertNull($catalog->get('de', 'home.title'));
        self::assertNull($catalog->get('en', 'missing'));
        self::assertNull($catalog->get('../en', 'home.title'));
        self::assertTrue($catalog->has('en', 'home.title'));
        self::assertFalse($catalog->has('en', 'home.missing'));

        file_put_contents($this->dir . '/en.json', json_encode(['home' => ['title' => 'Changed']], JSON_THROW_ON_ERROR));
        self::assertSame('Home', $catalog->get('en', 'home.title'));
        $catalog->clear();
        self::assertSame('Changed', $catalog->get('en', 'home.title'));
    }

    #[Test]
    public function itThrowsOnInvalidJsonCatalog(): void
    {
        $path = $this->dir . '/en.json';
        file_put_contents($path, '{broken');
        $catalog = new JsonFileCatalog($this->dir);

        try {
            $catalog->get('en', 'a');
            self::fail('Broken JSON must fail');
        } catch (InvalidCatalogException) {
            self::addToAssertionCount(1);
        }

        file_put_contents($path, json_encode(['a' => 123], JSON_THROW_ON_ERROR));
        $catalog->clear();
        $this->expectException(InvalidCatalogException::class);
        $catalog->get('en', 'a');
    }

    #[Test]
    public function itLoadsPhpCatalogsAndValidatesReturnValue(): void
    {
        file_put_contents($this->dir . '/en.php', "<?php return ['home' => ['title' => 'Home'], 'count' => '1'];");
        file_put_contents($this->dir . '/ru.php', "<?php return ['home' => ['title' => 'Дом']];");
        file_put_contents($this->dir . '/bad.php', "<?php return 'not-an-array';");

        $catalog = new PhpFileCatalog($this->dir);
        self::assertSame(['bad', 'en', 'ru'], $catalog->locales());
        self::assertSame('Home', $catalog->get('en', 'home.title'));
        self::assertSame('1', $catalog->get('en', 'count'));
        self::assertTrue($catalog->has('ru', 'home.title'));
        self::assertNull($catalog->get('de', 'home.title'));

        $this->expectException(InvalidCatalogException::class);
        $catalog->get('bad', 'anything');
    }

    #[Test]
    public function itReturnsEmptyLocalesForMissingDirectory(): void
    {
        $catalog = new JsonFileCatalog($this->dir . '/missing');

        self::assertSame([], $catalog->locales());
        self::assertNull($catalog->get('en', 'key'));
    }
}
