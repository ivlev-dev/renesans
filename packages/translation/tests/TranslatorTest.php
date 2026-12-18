<?php

declare(strict_types=1);

namespace Renesans\Translation\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Translation\Catalogs\ArrayCatalog;
use Renesans\Translation\InvalidCatalogException;
use Renesans\Translation\Translator;

final class TranslatorTest extends TestCase
{
    private function translator(): Translator
    {
        return new Translator(new ArrayCatalog([
            'en' => [
                'greeting' => 'Hello, :name! ({name})',
                'nested' => ['deep' => ['key' => 'Deep value for :user']],
                'flat.key' => 'Flat dotted value',
                'url' => 'Visit https://example.com/:path',
            ],
            'ru' => [
                'greeting' => 'Привет, :name! ({name})',
                'only_ru' => 'Только русский',
            ],
        ]), 'en', 'en');
    }

    #[Test]
    public function itTranslatesNestedAndFlatKeysWithPlaceholders(): void
    {
        $translator = $this->translator();

        self::assertSame('Hello, Alice! (Alice)', $translator->translate('greeting', ['name' => 'Alice']));
        self::assertSame('Deep value for Bob', $translator->translate('nested.deep.key', ['user' => 'Bob']));
        self::assertSame('Flat dotted value', $translator->translate('flat.key'));
        self::assertSame('Visit https://example.com/home', $translator->translate('url', ['path' => 'home']));
        self::assertSame('Hello, :name! ({name})', $translator->translate('greeting'));
        self::assertSame('Deep value for 42', $translator->translate('nested.deep.key', ['user' => 42]));
    }

    #[Test]
    public function itReturnsKeyForMissingTranslation(): void
    {
        $translator = $this->translator();
        self::assertSame('missing.key', $translator->translate('missing.key'));
        self::assertSame('missing.key', $translator->translate('missing.key', ['name' => 'x']));
    }

    #[Test]
    public function itSwitchesLocaleAndUsesFallback(): void
    {
        $translator = $this->translator();
        $translator->setLocale('ru');

        self::assertSame('ru', $translator->getLocale());
        self::assertSame('en', $translator->getFallbackLocale());
        self::assertSame('Привет, Иван! (Иван)', $translator->translate('greeting', ['name' => 'Иван']));
        self::assertSame('Deep value for X', $translator->translate('nested.deep.key', ['user' => 'X']));
        self::assertTrue($translator->has('only_ru'));
        self::assertTrue($translator->has('greeting'));
        self::assertFalse($translator->has('absent'));

        $translator->setFallbackLocale(null);
        self::assertNull($translator->getFallbackLocale());
        self::assertSame('nested.deep.key', $translator->translate('nested.deep.key'));
        self::assertFalse($translator->has('nested.deep.key'));
    }

    #[Test]
    public function itSupportsExplicitLocaleArgumentAndAvailableLocales(): void
    {
        $translator = $this->translator();

        self::assertSame('Только русский', $translator->translate('only_ru', [], 'ru'));
        self::assertSame('en', $translator->getLocale());
        self::assertSame(['en', 'ru'], $translator->availableLocales());
    }

    #[Test]
    public function itRejectsInvalidLocales(): void
    {
        $translator = $this->translator();

        foreach (['', 'en/US', 'ru lang'] as $locale) {
            try {
                $translator->setLocale($locale);
                self::fail('Locale must be validated: ' . $locale);
            } catch (InvalidCatalogException) {
                self::assertTrue(true);
            }
        }

        $this->expectException(InvalidCatalogException::class);
        $translator->setFallbackLocale('bad!');
    }

    #[Test]
    public function itThrowsOnUnsupportedPlaceholderValue(): void
    {
        $this->expectException(\Renesans\Translation\TranslationException::class);
        /** @var array<string, scalar|\Stringable|null> $replace */
        $replace = ['name' => ['array']];
        $this->translator()->translate('greeting', $replace);
    }

    #[Test]
    public function itReplacesStringableAndNullValues(): void
    {
        $translator = $this->translator();
        $value = new class implements \Stringable {
            public function __toString(): string
            {
                return 'Object';
            }
        };

        self::assertSame('Hello, Object! (Object)', $translator->translate('greeting', ['name' => $value]));
        self::assertSame('Hello, ! ()', $translator->translate('greeting', ['name' => null]));
    }
}
