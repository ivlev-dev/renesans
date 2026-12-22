<?php

declare(strict_types=1);

namespace Renesans\Translation\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Translation\Catalogs\DatabaseCatalog;
use Renesans\Translation\DatabaseCatalogInterface;
use Renesans\Translation\InvalidCatalogException;

final class DatabaseCatalogTest extends TestCase
{
    #[Test]
    public function itLoadsDatabaseCatalogLazilyAndCachesResults(): void
    {
        $source = new class () implements DatabaseCatalogInterface {
            public int $loads = 0;

            /** @var array<string, array<string, mixed>> */
            public array $data = [
                'en' => ['messages' => ['hello' => 'Hello :name']],
                'ru' => ['messages' => ['hello' => 'Привет, :name']],
            ];

            public function load(string $locale): ?array
            {
                $this->loads++;

                return $this->data[$locale] ?? null;
            }

            public function locales(): array
            {
                return array_keys($this->data);
            }
        };

        $catalog = new DatabaseCatalog($source);

        self::assertSame(['en', 'ru'], $catalog->locales());
        self::assertSame(0, $source->loads);
        $hello = $catalog->get('en', 'messages.hello');
        self::assertSame('Hello :name', $hello);
        $helloAgain = $catalog->get('en', 'messages.hello');
        self::assertSame($hello, $helloAgain);
        self::assertSame(1, $source->loads);
        self::assertTrue($catalog->has('ru', 'messages.hello'));
        self::assertFalse($catalog->has('en', 'messages.missing'));
        self::assertNull($catalog->get('de', 'messages.hello'));
        self::assertNull($catalog->get('de', 'messages.hello'));
        self::assertSame(3, $source->loads);

        $catalog->clear();
        self::assertSame('Привет, :name', $catalog->get('ru', 'messages.hello'));
        self::assertSame(4, $source->loads);
    }

    #[Test]
    public function itSupportsCallableLoaderAndExplicitLocales(): void
    {
        $calls = [];
        $catalog = new DatabaseCatalog(
            static function (string $locale) use (&$calls): ?array {
                $calls[] = $locale;

                return match ($locale) {
                    'en' => ['greeting' => 'Hello'],
                    'ru' => ['greeting' => 'Привет'],
                    default => null,
                };
            },
            ['en', 'ru'],
        );

        self::assertSame(['en', 'ru'], $catalog->locales());
        self::assertSame('Hello', $catalog->get('en', 'greeting'));
        self::assertSame('Привет', $catalog->get('ru', 'greeting'));
        self::assertNull($catalog->get('de', 'greeting'));
        self::assertSame(['en', 'ru', 'de'], $calls);
    }

    #[Test]
    public function itRejectsInvalidLoaderResultsAndLocales(): void
    {
        $invalidType = new DatabaseCatalog(static fn (string $locale): string => 'not-an-array');
        try {
            $invalidType->get('en', 'key');
            self::fail('Expected InvalidCatalogException');
        } catch (InvalidCatalogException) {
            self::addToAssertionCount(1);
        }

        $invalidStructure = new DatabaseCatalog(static fn (string $locale): array => ['key' => 123]);
        try {
            $invalidStructure->get('en', 'key');
            self::fail('Expected InvalidCatalogException');
        } catch (InvalidCatalogException) {
            self::addToAssertionCount(1);
        }

        $version = new DatabaseCatalog(static fn (string $locale): array => ['key' => 'value']);
        try {
            $version->get('../en', 'key');
            self::fail('Expected InvalidCatalogException');
        } catch (InvalidCatalogException) {
            self::addToAssertionCount(1);
        }
    }
}
