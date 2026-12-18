<?php

declare(strict_types=1);

namespace Renesans\Translation\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Translation\Catalogs\ArrayCatalog;
use Renesans\Translation\ChoiceSelector;
use Renesans\Translation\LocaleNegotiator;
use Renesans\Translation\TranslationException;
use Renesans\Translation\Translator;

final class OptimizationTest extends TestCase
{
    #[Test]
    public function itReusesCompiledTemplatesWithDifferentReplacements(): void
    {
        $translator = new Translator(new ArrayCatalog([
            'en' => [
                'greeting' => 'Hello, :name! ({name})',
                'mixed' => 'Hi {user.name}, :flag :missing',
            ],
        ]), 'en');

        self::assertSame('Hello, Alice! (Alice)', $translator->translate('greeting', ['name' => 'Alice']));
        self::assertSame('Hello, Bob! (Bob)', $translator->translate('greeting', ['name' => 'Bob']));
        self::assertSame('Hello, ! ()', $translator->translate('greeting', ['name' => null]));
        self::assertSame('Hello, 1! (1)', $translator->translate('greeting', ['name' => true]));
        self::assertSame('Hello, ! ()', $translator->translate('greeting', ['name' => false]));
        self::assertSame(
            'Hi Ada, 1 :missing',
            $translator->translate('mixed', ['user.name' => 'Ada', 'flag' => true, 'unused' => ['array']]),
        );
        self::assertSame('Hi {user.name}, :flag :missing', $translator->translate('mixed'));
    }

    #[Test]
    public function itThrowsForUsedUnsupportedPlaceholderEvenAfterTemplateCache(): void
    {
        $translator = new Translator(new ArrayCatalog([
            'en' => ['greeting' => 'Hello, :name!'],
        ]), 'en');

        self::assertSame('Hello, Alice!', $translator->translate('greeting', ['name' => 'Alice']));

        /** @var array<string, mixed> $replace */
        $replace = ['name' => ['array']];

        $this->expectException(TranslationException::class);
        $translator->translate('greeting', $replace);
    }

    #[Test]
    public function itReusesCompiledChoiceTemplatesAcrossNumbers(): void
    {
        $template = 'one: :count item|few: :count items few|many: :count items many|other: :count items';

        self::assertSame(':count item', ChoiceSelector::select($template, 1, 'ru'));
        self::assertSame(':count items few', ChoiceSelector::select($template, 2, 'ru'));
        self::assertSame(':count items many', ChoiceSelector::select($template, 5, 'ru'));
        self::assertSame(':count items', ChoiceSelector::select($template, 1.5, 'ru'));
        self::assertSame(':count item', ChoiceSelector::select($template, 1, 'ru'));
    }

    #[Test]
    public function itParsesEdgeQualityValuesWithoutRegexDrift(): void
    {
        $negotiator = new LocaleNegotiator();
        $parsed = $negotiator->parse('en;q=0.3, ru;Q = 0.7, de;q=0.1234, fr;q=1.5, es;q=0.5x, it;q=0.000');

        self::assertSame(['de' => 1.0, 'fr' => 1.0, 'es' => 1.0, 'ru' => 0.7, 'en' => 0.3], $parsed);
        self::assertSame(['ru' => 0.9, 'en' => 0.5], $negotiator->parse('ru;q=0.9, ru;q=0.1, en;q=0.5'));
    }

    #[Test]
    public function itNegotiatesTiesDuplicatesAndWildcardsConsistently(): void
    {
        $negotiator = new LocaleNegotiator();

        self::assertSame('de', $negotiator->negotiate('de;q=0.8, en;q=0.8', ['en', 'de']));
        self::assertSame('de', $negotiator->negotiate('de;q=0.8, en;q=0.8', ['de', 'en']));
        self::assertSame('en-GB', $negotiator->negotiate('en-AU;q=0.8, en;q=0.8', ['en-GB', 'en']));
        self::assertSame('ru', $negotiator->negotiate('*;q=0.8, en;q=0.8', ['en', 'ru'], 'ru'));
        self::assertSame('en', $negotiator->negotiate('en;q=0.8, *;q=0.8', ['en', 'ru'], 'ru'));
        self::assertSame('ru', $negotiator->negotiate('ru;q=0.1, ru;q=0.9', ['en', 'ru']));
        self::assertSame('ru', $negotiator->negotiate('ru;q=0, ru;q=0.4, en;q=0.3', ['en', 'ru']));
        self::assertSame('ru', $negotiator->negotiate('*;q=0.9, en;q=0.5', ['ru', 'en']));
        self::assertSame('en', $negotiator->negotiate('*;q=0.5, en;q=0.9', ['ru', 'en']));
    }
}
