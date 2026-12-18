<?php

declare(strict_types=1);

namespace Renesans\Translation\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Translation\Catalogs\ArrayCatalog;
use Renesans\Translation\Pluralizer;
use Renesans\Translation\Translator;

final class ChoiceTest extends TestCase
{
    private function translator(): Translator
    {
        return new Translator(new ArrayCatalog([
            'en' => [
                'apples_explicit' => '{0} No apples|[1,4] :count apples|[5,*] :count apples',
                'apples_category' => 'one: :count apple|other: :count apples',
                'items' => 'one: {count} item|other: {count} items',
                'fallback_other' => 'one: one thing|other: :count things',
                'plain' => 'just text',
                'brace_placeholder' => '{name} says hi | hello',
                'fraction' => 'one: :count unit|other: :count units',
            ],
            'ru' => [
                'apples' => 'one: :count яблоко|few: :count яблока|many: :count яблок|other: :count яблока',
                'without_few' => 'one: одна|other: :count штук',
            ],
            'fr' => [
                'apples' => 'one: :count pomme|other: :count pommes',
            ],
            'ja' => [
                'apples' => 'other: :count 個',
            ],
        ]), 'en', 'en');
    }

    #[Test]
    public function itSelectsExplicitIntervals(): void
    {
        $translator = $this->translator();

        self::assertSame('No apples', $translator->transChoice('apples_explicit', 0));
        self::assertSame('1 apples', $translator->transChoice('apples_explicit', 1));
        self::assertSame('4 apples', $translator->transChoice('apples_explicit', 4));
        self::assertSame('5 apples', $translator->transChoice('apples_explicit', 5));
        self::assertSame('100 apples', $translator->transChoice('apples_explicit', 100));
        $translator->setLocale('ru');
        self::assertSame('3 apples', $translator->transChoice('apples_explicit', 3));
    }

    #[Test]
    public function itSelectsEnglishCategories(): void
    {
        $translator = $this->translator();

        self::assertSame('0 apples', $translator->translateChoice('apples_category', 0));
        self::assertSame('1 apple', $translator->translateChoice('apples_category', 1));
        self::assertSame('2 apples', $translator->translateChoice('apples_category', 2));
        self::assertSame('42 apples', $translator->translateChoice('apples_category', 42));
        self::assertSame('1 item', $translator->translateChoice('items', 1));
        self::assertSame('3 items', $translator->translateChoice('items', 3));
    }

    #[Test]
    public function itSelectsRussianCategories(): void
    {
        $translator = $this->translator();
        $expected = [
            0 => '0 яблок',
            1 => '1 яблоко',
            2 => '2 яблока',
            5 => '5 яблок',
            11 => '11 яблок',
            21 => '21 яблоко',
            22 => '22 яблока',
            25 => '25 яблок',
            101 => '101 яблоко',
            111 => '111 яблок',
        ];

        foreach ($expected as $number => $text) {
            self::assertSame($text, $translator->translateChoice('apples', $number, [], 'ru'));
        }

        self::assertSame('1.5 яблока', $translator->translateChoice('apples', 1.5, [], 'ru'));
    }

    #[Test]
    public function itFallsBackToOtherCategoryAndSupportsOtherLocales(): void
    {
        $translator = $this->translator();

        self::assertSame('одна', $translator->translateChoice('without_few', 1, [], 'ru'));
        self::assertSame('3 штук', $translator->translateChoice('without_few', 3, [], 'ru'));
        self::assertSame('0 pomme', $translator->translateChoice('apples', 0, [], 'fr'));
        self::assertSame('1 pomme', $translator->translateChoice('apples', 1, [], 'fr'));
        self::assertSame('2 pommes', $translator->translateChoice('apples', 2, [], 'fr'));
        self::assertSame('5 個', $translator->translateChoice('apples', 5, [], 'ja'));
        self::assertSame('one thing', $translator->translateChoice('fallback_other', 1));
        self::assertSame('10 things', $translator->translateChoice('fallback_other', 10));
    }

    #[Test]
    public function itPluralizesFractionsAndNegativeNumbers(): void
    {
        $translator = $this->translator();

        self::assertSame('1 unit', $translator->translateChoice('fraction', 1.0));
        self::assertSame('1.5 units', $translator->translateChoice('fraction', 1.5));
        self::assertSame('-2 units', $translator->translateChoice('fraction', -2));
        self::assertSame('-1 unit', $translator->translateChoice('fraction', -1));
    }

    #[Test]
    public function itKeepsTemplateForNonChoiceAndMissingKeys(): void
    {
        $translator = $this->translator();

        self::assertSame('just text', $translator->transChoice('plain', 5));
        self::assertSame('Bob says hi | hello', $translator->transChoice('brace_placeholder', 2, ['name' => 'Bob']));
        self::assertSame('missing.key', $translator->transChoice('missing.key', 3));
    }

    #[Test]
    public function itAllowsOverridingReplacementsButCountWins(): void
    {
        $translator = new Translator(new ArrayCatalog([
            'en' => ['msg' => 'one: :count :label|other: :count :label'],
        ]), 'en');

        self::assertSame('2 many', $translator->transChoice('msg', 2, ['label' => 'many', 'count' => 'ignored']));
    }

    #[Test]
    public function itExposesPluralizerCategories(): void
    {
        self::assertSame('one', Pluralizer::category('en', 1));
        self::assertSame('other', Pluralizer::category('en', 0));
        self::assertSame('one', Pluralizer::category('ru', 21));
        self::assertSame('few', Pluralizer::category('ru', 22));
        self::assertSame('many', Pluralizer::category('ru', 25));
        self::assertSame('other', Pluralizer::category('ru', 1.5));
        self::assertSame('many', Pluralizer::category('pl', 5));
        self::assertSame('few', Pluralizer::category('pl', 2));
        self::assertSame('other', Pluralizer::category('ja', 1));
        self::assertSame('one', Pluralizer::category('fr', 0));
    }
}
