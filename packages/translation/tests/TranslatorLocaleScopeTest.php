<?php

declare(strict_types=1);

namespace Renesans\Translation\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Translation\Catalogs\ArrayCatalog;
use Renesans\Translation\Translator;
use Renesans\Translation\ValidationTranslator;
use RuntimeException;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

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

    #[Test]
    public function setLocaleInsideCoroutinesIsIsolatedAndDoesNotMutateBaseLocale(): void
    {
        $loop = new EventLoop();
        Loop::set($loop);

        try {
            $translator = $this->translator();
            $results = [];

            $ru = async(static function () use ($translator, &$results): void {
                $before = $translator->getLocale();
                $translator->setLocale('ru');
                delay(0.005);
                $results['ru'] = [
                    'before' => $before,
                    'locale' => $translator->getLocale(),
                    'text' => $translator->translate('hello'),
                    'base' => $translator->getBaseLocale(),
                ];
            });
            $de = async(static function () use ($translator, &$results): void {
                $before = $translator->getLocale();
                $translator->setLocale('de');
                delay(0.005);
                $results['de'] = [
                    'before' => $before,
                    'locale' => $translator->getLocale(),
                    'text' => $translator->translate('hello'),
                    'base' => $translator->getBaseLocale(),
                ];
            });

            $this->runLoop($loop);
            await($ru);
            await($de);

            self::assertSame(
                ['before' => 'en', 'locale' => 'ru', 'text' => 'Привет', 'base' => 'en'],
                $results['ru'],
            );
            self::assertSame(
                ['before' => 'en', 'locale' => 'de', 'text' => 'Hallo', 'base' => 'en'],
                $results['de'],
            );
            self::assertSame('en', $translator->getBaseLocale());
            self::assertSame('en', $translator->getLocale());
            self::assertSame('Hello', $translator->translate('hello'));
        } finally {
            Loop::reset();
        }
    }

    private function runLoop(EventLoop $loop, float $timeoutSeconds = 1.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeoutSeconds * 1_000_000_000);

        while (!$loop->isIdle()) {
            $now = \hrtime(true);
            if ($now >= $deadline) {
                self::fail('Event loop did not become idle in time');
            }

            $remaining = min(20_000_000, $deadline - $now);
            $loop->runOnce(Duration::fromNanoseconds(max(1, $remaining)));
        }
    }
}
