<?php

declare(strict_types=1);

namespace Renesans\Translation\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Translation\Catalogs\ArrayCatalog;
use Renesans\Translation\Translator;
use Renesans\Translation\ValidationTranslator;

final class ValidationTranslatorTest extends TestCase
{
    private function translator(): Translator
    {
        return new Translator(new ArrayCatalog([
            'en' => [
                'validation' => [
                    'required' => 'The :field field is required.',
                    'items' => 'one: :count item for :field|other: :count items for :field',
                ],
            ],
            'ru' => [
                'validation' => [
                    'required' => 'Поле :field обязательно.',
                    'items' => 'one: :count товар для :field|few: :count товара для :field|many: :count товаров для :field|other: :count товара для :field',
                ],
            ],
        ]), 'en', 'en');
    }

    #[Test]
    public function itTranslatesFullAndShortValidationKeysWithPlaceholders(): void
    {
        $translator = $this->translator();
        $adapter = new ValidationTranslator($translator);

        self::assertSame('The name field is required.', $adapter('validation.required', ['field' => 'name']));
        self::assertSame('The email field is required.', $adapter->translate('required', ['field' => 'email']));
        self::assertNull($adapter('validation.missing', []));
        self::assertNull($adapter('unknown.key'));

        $translator->setLocale('ru');
        self::assertSame('Поле name обязательно.', $adapter('validation.required', ['field' => 'name']));
        self::assertSame('Поле email обязательно.', $adapter('required', ['field' => 'email']));
    }

    #[Test]
    public function itSupportsPluralizedValidationMessages(): void
    {
        $adapter = new ValidationTranslator($this->translator(), 'validation.');

        self::assertSame('1 item for cart', $adapter->translateChoice('items', 1, ['field' => 'cart']));
        self::assertSame('3 items for cart', $adapter->translateChoice('validation.items', 3, ['field' => 'cart']));

        $adapterRu = new ValidationTranslator(new Translator(new ArrayCatalog([
            'ru' => [
                'validation' => [
                    'items' => 'one: :count товар для :field|few: :count товара для :field|many: :count товаров для :field|other: :count товара для :field',
                ],
            ],
        ]), 'ru', 'ru'));
        self::assertSame('1 товар для cart', $adapterRu->translateChoice('items', 1, ['field' => 'cart']));
        self::assertSame('2 товара для cart', $adapterRu->translateChoice('items', 2, ['field' => 'cart']));
        self::assertSame('5 товаров для cart', $adapterRu->translateChoice('items', 5, ['field' => 'cart']));
        self::assertSame('1.5 товара для cart', $adapterRu->translateChoice('items', 1.5, ['field' => 'cart']));
        self::assertNull($adapterRu->translateChoice('missing', 2));
    }

    #[Test]
    public function itUsesFallbackLocaleForMissingValidationMessages(): void
    {
        $translator = new Translator(new ArrayCatalog([
            'en' => ['validation' => ['required' => 'Required :field']],
            'ru' => ['validation' => ['required' => 'Нужно :field']],
        ]), 'ru', 'en');
        $adapter = new ValidationTranslator($translator);

        self::assertSame('Нужно name', $adapter('validation.required', ['field' => 'name']));
        $translator->setLocale('de');
        self::assertSame('Required name', $adapter('validation.required', ['field' => 'name']));
    }

    #[Test]
    public function itRejectsEmptyPrefix(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ValidationTranslator($this->translator(), '');
    }
}
