<?php

declare(strict_types=1);

namespace Renesans\Translation\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Translation\Catalogs\ArrayCatalog;
use Renesans\Translation\Translator;
use Renesans\Translation\ValidationTranslator;
use RuntimeException;

final class TranslatorLocaleScopeTest extends TestCase
{
    private function translator(): Translator
    {
        return new Translator(new ArrayCatalog([
            'en' => [
                'hello' => 'Hello',
                'validation' => ['required' => 'Field :field is required (en).'],
            ],
            'ru' => [
                'hello' => 'Привет',
                'validation' => ['required' => 'Поле :field обязательно (ru).'],
            ],
            'de' => [
                'hello' => 'Hallo',
                'validation' => ['required' => 'Feld :field erforderlich (de).'],
            ],
        ]), 'en', 'en');
    }

    #[Test]
    public function withLocaleReturnsIndependentTranslatorCopy(): void
    {
        $base = $this->translator();
        $scoped = $base->withLocale('ru');

        self::assertNotSame($base, $scoped);
        self::assertSame('en', $base->getLocale());
        self::assertSame('en', $base->getBaseLocale());
        self::assertSame('Hello', $base->translate('hello'));
        self::assertSame('ru', $scoped->getLocale());
        self::assertSame('ru', $scoped->getBaseLocale());
        self::assertSame('Привет', $scoped->translate('hello'));
        self::assertSame('en', $scoped->getFallbackLocale());

        $scoped->setLocale('de');
        self::assertSame('de', $scoped->getLocale());
        self::assertSame('Hallo', $scoped->translate('hello'));
        self::assertSame('en', $base->getLocale());
        self::assertSame('Hello', $base->translate('hello'));
    }

    #[Test]
    public function runWithLocaleScopesAndRestoresOnSuccessAndException(): void
    {
        $translator = $this->translator();
        $adapter = new ValidationTranslator($translator);

        $inside = $translator->runWithLocale('ru', static function () use ($translator, $adapter): array {
            return [
                $translator->getLocale(),
                $translator->getBaseLocale(),
                $translator->translate('hello'),
                $translator->translateChoice('hello', 1),
                $adapter('validation.required', ['field' => 'name']),
                $adapter->translateChoice('validation.required', 1, ['field' => 'email']),
            ];
        });

        self::assertSame(
            ['ru', 'en', 'Привет', 'Привет', 'Поле name обязательно (ru).', 'Поле email обязательно (ru).'],
            $inside,
        );
        self::assertSame('en', $translator->getBaseLocale());
        self::assertSame('en', $translator->getLocale());
        self::assertSame('Hello', $translator->translate('hello'));
        self::assertSame('Field name is required (en).', $adapter('validation.required', ['field' => 'name']));

        try {
            $translator->runWithLocale('ru', static function (): void {
                self::throwBoom();
            });
            self::fail('Expected RuntimeException');
        } catch (RuntimeException $exception) {
            self::assertSame('boom', $exception->getMessage());
        }

        self::assertSame('en', $translator->getLocale());
        self::assertSame('Hello', $translator->translate('hello'));
    }

    private static function throwBoom(): void
    {
        throw new RuntimeException('boom');
    }

    #[Test]
    public function nestedScopesAndSetLocaleInsideScopeDoNotTouchBaseLocale(): void
    {
        $translator = $this->translator();

        $translator->runWithLocale('ru', static function () use ($translator): void {
            self::assertSame('ru', $translator->getLocale());

            $translator->runWithLocale('de', static function () use ($translator): void {
                self::assertSame('de', $translator->getLocale());
                $translator->setLocale('ru');
                self::assertSame('ru', $translator->getLocale());
            });

            self::assertSame('ru', $translator->getLocale());
            $translator->setLocale('de');
            self::assertSame('de', $translator->getLocale());
            self::assertSame('en', $translator->getBaseLocale());
        });

        self::assertSame('en', $translator->getLocale());
        self::assertSame('en', $translator->getBaseLocale());
        self::assertSame('Hello', $translator->translate('hello'));
    }

    #[Test]
    public function setLocaleOutsideScopeStillMutatesBaseLocale(): void
    {
        $translator = $this->translator();
        $translator->setLocale('ru');

        self::assertSame('ru', $translator->getBaseLocale());
        self::assertSame('ru', $translator->getLocale());
        self::assertSame('Привет', $translator->translate('hello'));
    }
}
