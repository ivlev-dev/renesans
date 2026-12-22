<?php

declare(strict_types=1);

namespace Renesans\Validation\Tests;

require_once __DIR__ . '/Fixtures/RuleFixtures.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Translation\Catalogs\ArrayCatalog;
use Renesans\Translation\Translator;
use Renesans\Translation\ValidationTranslator;
use Renesans\Validation\Attribute\Email;
use Renesans\Validation\Attribute\Required;
use Renesans\Validation\MessageTranslatorInterface;
use Renesans\Validation\Tests\Fixtures\MemoryPresenceChecker;
use Renesans\Validation\Tests\Fixtures\TranslatedDto;
use Renesans\Validation\Tests\Fixtures\UserRecordDto;
use Renesans\Validation\Validator;

final class TranslationIntegrationTest extends TestCase
{
    #[Test]
    public function validatorTranslatesMessagesThroughValidationTranslator(): void
    {
        $translator = new Translator(new ArrayCatalog([
            'ru' => [
                'validation' => [
                    'required' => 'Поле :field обязательно.',
                    'email' => 'Поле :field содержит некорректный email: :value.',
                    'length' => 'Поле :field: длина от :min до :max (сейчас :length), значение :value.',
                    'unique' => 'Поле :field уже занято в :resource.:column.',
                ],
            ],
        ]), 'ru');

        $checker = new MemoryPresenceChecker([
            ['id' => 1, 'email' => 'existing@example.com'],
        ]);
        $validator = new Validator(
            translator: new ValidationTranslator($translator),
            presenceChecker: $checker,
        );

        $required = $validator->validate(new TranslatedDto(name: null));
        self::assertSame(
            ['name' => ['Поле name обязательно.']],
            $required->getErrors(),
        );

        $format = $validator->validate(new TranslatedDto(name: 'ab', email: 'bad'));
        self::assertSame(
            [
                'name' => ['Поле name: длина от 3 до 8 (сейчас 2), значение ab.'],
                'email' => ['Поле email содержит некорректный email: bad.'],
            ],
            $format->getErrors(),
        );

        $unique = $validator->validate(new UserRecordDto(newEmail: 'existing@example.com'));
        self::assertSame(
            ['newEmail' => ['Поле newEmail уже занято в users.email.']],
            $unique->getErrors(),
        );
    }

    #[Test]
    public function missingTranslationFallsBackToDefaultEnglishMessage(): void
    {
        $translator = new Translator(new ArrayCatalog([
            'ru' => [
                'validation' => [
                    'required' => 'Поле :field обязательно.',
                ],
            ],
        ]), 'ru');
        $validator = new Validator(translator: new ValidationTranslator($translator));

        $result = $validator->validate(new TranslatedDto(name: 'Alice', email: 'bad'));
        self::assertSame(
            ['email' => ['This value is not a valid email address.']],
            $result->getErrors(),
        );
    }

    #[Test]
    public function customMessageOverridesTranslatorAndParamsArePassed(): void
    {
        $messageTranslator = new class () implements MessageTranslatorInterface {
            /** @var list<array{key: string, replace: array<string, mixed>}> */
            public array $calls = [];

            public function translate(string $key, array $replace = []): ?string
            {
                $this->calls[] = ['key' => $key, 'replace' => $replace];

                return match ($key) {
                    'validation.email' => 'Translated email for {{field}} = {{value}}',
                    default => null,
                };
            }
        };

        $validator = new Validator(translator: $messageTranslator);

        $custom = $validator->validateValue(null, new Required(message: 'Custom {{value}}'), 'field');
        self::assertSame('Custom ', $custom->firstViolation()?->message);

        $translated = $validator->validateValue('bad', new Email(), 'contact.email');
        self::assertSame('Translated email for contact.email = bad', $translated->firstViolation()?->message);
        $calls = $messageTranslator->calls;
        self::assertCount(1, $calls);
        self::assertSame('validation.email', $calls[0]['key']);
        self::assertSame('contact.email', $calls[0]['replace']['field']);
        self::assertSame('bad', $calls[0]['replace']['value']);

        $fallback = $validator->validateValue(null, new Required(), 'title');
        self::assertSame('This value is required.', $fallback->firstViolation()?->message);
        $allCalls = $messageTranslator->calls;
        self::assertCount(2, $allCalls);
        self::assertSame('validation.required', $allCalls[1]['key']);
        self::assertSame('title', $allCalls[1]['replace']['field']);
    }

    #[Test]
    public function callableTranslatorIsSupportedAndNullMeansFallback(): void
    {
        $seen = [];
        $validator = new Validator(translator: static function (string $key, array $replace) use (&$seen): ?string {
            $seen[] = $key;
            if ($key === 'validation.required') {
                return 'Callable {{field}}={{value}}';
            }

            return null;
        });

        $result = $validator->validateValue(null, new Required(), 'name');
        self::assertSame('Callable name=', $result->firstViolation()?->message);
        self::assertSame(['validation.required'], $seen);

        $fallback = $validator->validateValue('bad', new Email(), 'email');
        self::assertSame('This value is not a valid email address.', $fallback->firstViolation()?->message);
        self::assertSame(['validation.required', 'validation.email'], $seen);
    }
}
