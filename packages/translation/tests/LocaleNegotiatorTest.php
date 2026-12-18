<?php

declare(strict_types=1);

namespace Renesans\Translation\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Translation\LocaleNegotiator;

final class LocaleNegotiatorTest extends TestCase
{
    #[Test]
    public function itParsesQualityWeights(): void
    {
        $negotiator = new LocaleNegotiator();
        $parsed = $negotiator->parse('en-US;q=0.8, ru;q=1.0, de;q=0, fr;q=0.5, invalid tag;q=0.9');

        self::assertSame(['ru' => 1.0, 'en-us' => 0.8, 'fr' => 0.5], $parsed);
    }

    #[Test]
    public function itNegotiatesByHighestQuality(): void
    {
        $negotiator = new LocaleNegotiator();
        $supported = ['en', 'ru', 'de'];

        self::assertSame('ru', $negotiator->negotiate('en;q=0.7, ru;q=0.9, de;q=0.8', $supported));
        self::assertSame('de', $negotiator->negotiate('en;q=0.7, de;q=0.8, ru;q=0.9', ['en', 'de']));
        self::assertSame('en', $negotiator->negotiate('en-US, ru;q=0.9', $supported));
    }

    #[Test]
    public function itMatchesPrimarySubtagToSupportedRegion(): void
    {
        $negotiator = new LocaleNegotiator();

        self::assertSame('pt-BR', $negotiator->negotiate('pt', ['en', 'pt-BR']));
        self::assertSame('en-GB', $negotiator->negotiate('en-AU, fr;q=0.5', ['en-GB', 'fr']));
        self::assertSame('fr', $negotiator->negotiate('de;q=0.5, fr;q=0.8', ['en', 'fr']));
    }

    #[Test]
    public function itSupportsWildcardAndFallback(): void
    {
        $negotiator = new LocaleNegotiator();

        self::assertSame('ru', $negotiator->negotiate('*', ['en', 'ru'], 'ru'));
        self::assertSame('en', $negotiator->negotiate('es-ES, *;q=0.5', ['en', 'ru']));
        self::assertSame('en', $negotiator->negotiate('es', ['en', 'ru']));
        self::assertSame('ru', $negotiator->negotiate('es', ['en', 'ru'], 'ru'));
        self::assertNull($negotiator->negotiate('', []));
        self::assertSame('en', $negotiator->negotiate('', ['en', 'ru']));
    }

    #[Test]
    public function itIgnoresZeroQuality(): void
    {
        $negotiator = new LocaleNegotiator();

        self::assertSame('en', $negotiator->negotiate('ru;q=0, en;q=0.1', ['en', 'ru']));
    }
}
