<?php

declare(strict_types=1);

namespace Renesans\Validation\Tests;

use ArrayObject;
use DateTimeImmutable;
use Generator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Validation\Attribute\Boolean;
use Renesans\Validation\Attribute\Choice;
use Renesans\Validation\Attribute\Count;
use Renesans\Validation\Attribute\DateTime;
use Renesans\Validation\Attribute\Each;
use Renesans\Validation\Attribute\Email;
use Renesans\Validation\Attribute\Integer;
use Renesans\Validation\Attribute\Length;
use Renesans\Validation\Attribute\NotBlank;
use Renesans\Validation\Attribute\Numeric;
use Renesans\Validation\Attribute\Positive;
use Renesans\Validation\Attribute\Range;
use Renesans\Validation\Attribute\Regex;
use Renesans\Validation\Attribute\Required;
use Renesans\Validation\Attribute\Url;
use Renesans\Validation\Attribute\Uuid;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\ValidationResult;
use Renesans\Validation\Validator;

final class ConstraintsTest extends TestCase
{
    #[Test]
    public function requiredRejectsOnlyNull(): void
    {
        $validator = new Validator();

        self::assertFalse($validator->validateValue(null, new Required())->isValid());

        foreach (['', '0', false, 0, [], new \stdClass()] as $value) {
            self::assertTrue($validator->validateValue($value, new Required())->isValid());
        }

        $result = $validator->validateValue(null, new Required(), 'field');
        self::assertFalse($result->isValid());
        $violation = $result->firstViolation();
        self::assertNotNull($violation);
        self::assertSame('field', $violation->propertyPath);
        self::assertSame('required', $violation->code);
        self::assertNull($violation->invalidValue);
        self::assertSame(Required::class, $violation->constraintClass);
    }

    #[Test]
    public function requiredSupportsCustomMessage(): void
    {
        $result = (new Validator())->validateValue(null, new Required(message: 'Value {{value}} is mandatory'));

        self::assertSame('Value  is mandatory', $result->firstViolation()?->message);
    }

    #[Test]
    public function notBlankRejectsNullBlankStringsAndEmptyArrays(): void
    {
        $validator = new Validator();
        $constraint = new NotBlank();

        foreach ([null, '', '   ', "\t\n", []] as $value) {
            $result = $validator->validateValue($value, $constraint, 'field');
            self::assertFalse($result->isValid());
            self::assertSame('not_blank', $result->firstViolation()?->code);
            self::assertSame(NotBlank::class, $result->firstViolation()->constraintClass);
        }

        foreach (['a', '  a  ', '0', 0, 0.0, false, true, ['a'], new \stdClass()] as $value) {
            self::assertTrue($validator->validateValue($value, $constraint)->isValid());
        }
    }

    #[Test]
    public function notBlankSupportsCustomMessage(): void
    {
        $result = (new Validator())->validateValue('  ', new NotBlank(message: 'Blank value {{value}}'));

        self::assertSame('Blank value   ', $result->firstViolation()?->message);
    }

    #[Test]
    public function lengthChecksStringBoundsInclusively(): void
    {
        $validator = new Validator();
        $constraint = new Length(min: 3, max: 5);

        self::assertTrue($validator->validateValue('abc', $constraint)->isValid());
        self::assertTrue($validator->validateValue('abcde', $constraint)->isValid());

        $tooShort = $validator->validateValue('ab', $constraint, 'field');
        self::assertSame('length', $tooShort->firstViolation()?->code);
        self::assertSame(Length::class, $tooShort->firstViolation()->constraintClass);

        $tooLong = $validator->validateValue('abcdef', $constraint, 'field');
        self::assertSame('length', $tooLong->firstViolation()?->code);
    }

    #[Test]
    public function lengthUsesMultibyteLength(): void
    {
        $validator = new Validator();

        self::assertTrue($validator->validateValue('Привет', new Length(max: 6))->isValid());
        self::assertFalse($validator->validateValue('Привет', new Length(max: 5))->isValid());
        self::assertTrue($validator->validateValue('Привет', new Length(min: 6))->isValid());
    }

    #[Test]
    public function lengthSupportsOpenEndedBounds(): void
    {
        $validator = new Validator();

        self::assertTrue($validator->validateValue('a', new Length(min: 1))->isValid());
        self::assertFalse($validator->validateValue('', new Length(min: 1))->isValid());
        self::assertTrue($validator->validateValue('', new Length(max: 0))->isValid());
        self::assertTrue($validator->validateValue('abc', new Length())->isValid());
    }

    #[Test]
    public function lengthIgnoresNonStrings(): void
    {
        $validator = new Validator();
        $constraint = new Length(min: 10, max: 20);

        foreach ([null, 123, 12.5, true, [], new \stdClass()] as $value) {
            self::assertTrue($validator->validateValue($value, $constraint)->isValid());
        }
    }

    #[Test]
    public function lengthSupportsCustomMessageAndPlaceholders(): void
    {
        $result = (new Validator())->validateValue(
            'ab',
            new Length(min: 3, max: 5, message: 'Value "{{value}}" must be {{min}}-{{max}} chars'),
        );

        self::assertSame('Value "ab" must be 3-5 chars', $result->firstViolation()?->message);
    }

    #[Test]
    public function lengthRejectsInvalidConfiguration(): void
    {
        try {
            new Length(min: -1);
            self::fail('Expected exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new Length(max: -1);
            self::fail('Expected exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        new Length(min: 6, max: 5);
    }

    #[Test]
    public function rangeChecksNumbersInclusively(): void
    {
        $validator = new Validator();
        $constraint = new Range(min: 1, max: 10);

        foreach ([1, 10, 5, 1.5, 10.0, '1', '10', '5.5'] as $value) {
            self::assertTrue($validator->validateValue($value, $constraint)->isValid());
        }

        foreach ([0, 11, -1, '0', '10.1'] as $value) {
            $result = $validator->validateValue($value, $constraint, 'field');
            self::assertFalse($result->isValid());
            self::assertSame('range', $result->firstViolation()?->code);
            self::assertSame(Range::class, $result->firstViolation()->constraintClass);
        }
    }

    #[Test]
    public function rangeSupportsOpenEndedBounds(): void
    {
        $validator = new Validator();

        self::assertTrue($validator->validateValue(0, new Range(min: 0))->isValid());
        self::assertFalse($validator->validateValue(-1, new Range(min: 0))->isValid());
        self::assertTrue($validator->validateValue(5, new Range(max: 5))->isValid());
        self::assertFalse($validator->validateValue(6, new Range(max: 5))->isValid());
        self::assertTrue($validator->validateValue(999, new Range())->isValid());
    }

    #[Test]
    public function rangeRejectsNonNumericValuesAndSkipsNull(): void
    {
        $validator = new Validator();
        $constraint = new Range(min: 0, max: 10);

        self::assertTrue($validator->validateValue(null, $constraint)->isValid());

        foreach (['abc', '', true, false, [], new \stdClass()] as $value) {
            $result = $validator->validateValue($value, $constraint, 'field');
            self::assertFalse($result->isValid());
            self::assertSame('range', $result->firstViolation()?->code);
        }
    }

    #[Test]
    public function rangeSupportsCustomMessageAndPlaceholders(): void
    {
        $result = (new Validator())->validateValue(
            '20',
            new Range(min: 1, max: 10, message: '{{value}} is outside {{min}}..{{max}}'),
        );

        self::assertSame('20 is outside 1..10', $result->firstViolation()?->message);
    }

    #[Test]
    public function rangeRejectsInvalidConfiguration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Range(min: 10, max: 1);
    }

    #[Test]
    public function emailValidatesStringsAndSkipsNull(): void
    {
        $validator = new Validator();
        $constraint = new Email();

        self::assertTrue($validator->validateValue(null, $constraint)->isValid());
        self::assertTrue($validator->validateValue('user@example.com', $constraint)->isValid());

        foreach (['invalid', 'user@', 'a@b', 123, ['a@b.com']] as $value) {
            $result = $validator->validateValue($value, $constraint, 'email');
            self::assertFalse($result->isValid());
            self::assertSame('email', $result->firstViolation()?->code);
            self::assertSame(Email::class, $result->firstViolation()->constraintClass);
        }
    }

    #[Test]
    public function emailFastPathAcceptsCommonValidAddressesAndRejectsNearMisses(): void
    {
        $validator = new Validator();
        $constraint = new Email();

        foreach ([
            'first.last+tag@sub.example.co',
            'user_1%test@example-domain.com',
            'a@b.co',
        ] as $value) {
            self::assertTrue($validator->validateValue($value, $constraint)->isValid(), $value);
        }

        foreach ([
            '.user@example.com',
            'user..name@example.com',
            'user@-example.com',
            'user@example-.com',
            'user@.com',
            str_repeat('a', 65) . '@example.com',
        ] as $value) {
            self::assertFalse($validator->validateValue($value, $constraint)->isValid(), $value);
        }
    }

    #[Test]
    public function emailSupportsCustomMessage(): void
    {
        $result = (new Validator())->validateValue('bad', new Email(message: '"{{value}}" is bad email'));

        self::assertSame('"bad" is bad email', $result->firstViolation()?->message);
    }

    #[Test]
    public function urlValidatesStringsAndSkipsNull(): void
    {
        $validator = new Validator();
        $constraint = new Url();

        self::assertTrue($validator->validateValue(null, $constraint)->isValid());
        self::assertTrue($validator->validateValue('https://example.com/path?x=1', $constraint)->isValid());
        self::assertTrue($validator->validateValue('http://localhost:8080', $constraint)->isValid());

        foreach (['not-a-url', 'example.com', 123, []] as $value) {
            $result = $validator->validateValue($value, $constraint, 'site');
            self::assertFalse($result->isValid());
            self::assertSame('url', $result->firstViolation()?->code);
            self::assertSame(Url::class, $result->firstViolation()->constraintClass);
        }
    }

    #[Test]
    public function urlSupportsCustomMessage(): void
    {
        $result = (new Validator())->validateValue('nope', new Url(message: 'Bad URL {{value}}'));

        self::assertSame('Bad URL nope', $result->firstViolation()?->message);
    }

    #[Test]
    public function regexMatchesStringsAndSkipsNull(): void
    {
        $validator = new Validator();
        $constraint = new Regex('/^\d+$/');

        self::assertTrue($validator->validateValue(null, $constraint)->isValid());
        self::assertTrue($validator->validateValue('123', $constraint)->isValid());

        foreach (['abc', '123a', 123, []] as $value) {
            $result = $validator->validateValue($value, $constraint, 'code');
            self::assertFalse($result->isValid());
            self::assertSame('regex', $result->firstViolation()?->code);
            self::assertSame(Regex::class, $result->firstViolation()->constraintClass);
        }
    }

    #[Test]
    public function regexSupportsCustomMessage(): void
    {
        $result = (new Validator())->validateValue(
            'abc',
            new Regex('/^\d+$/', message: '{{value}} does not match {{pattern}}'),
        );

        self::assertSame('abc does not match /^\d+$/', $result->firstViolation()?->message);
    }

    #[Test]
    public function regexRejectsInvalidPattern(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Regex('[');
    }

    #[Test]
    public function choiceChecksAllowedValuesStrictlyByDefault(): void
    {
        $validator = new Validator();
        $constraint = new Choice(['a', 'b', 1]);

        self::assertTrue($validator->validateValue(null, $constraint)->isValid());
        self::assertTrue($validator->validateValue('a', $constraint)->isValid());
        self::assertTrue($validator->validateValue(1, $constraint)->isValid());

        foreach (['c', '1', 2, true] as $value) {
            $result = $validator->validateValue($value, $constraint, 'status');
            self::assertFalse($result->isValid());
            self::assertSame('choice', $result->firstViolation()?->code);
            self::assertSame(Choice::class, $result->firstViolation()->constraintClass);
        }
    }

    #[Test]
    public function choiceSupportsNonStrictComparisonAndCustomMessage(): void
    {
        $validator = new Validator();
        $constraint = new Choice([1, 2], message: 'Allowed: {{choices}}; got {{value}}', strict: false);

        self::assertTrue($validator->validateValue('1', $constraint)->isValid());

        $result = $validator->validateValue('3', $constraint, 'status');
        self::assertSame('Allowed: 1, 2; got 3', $result->firstViolation()?->message);
    }

    #[Test]
    public function choiceRejectsEmptyChoices(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Choice([]);
    }

    #[Test]
    public function numericValidatesNumbersAndNumericStrings(): void
    {
        $validator = new Validator();
        $constraint = new Numeric();

        self::assertTrue($validator->validateValue(null, $constraint)->isValid());

        foreach ([1, 1.5, '1', '-2.5', '1e3', '0.5'] as $value) {
            self::assertTrue($validator->validateValue($value, $constraint)->isValid());
        }

        foreach (['abc', '', '1a', true, false, [], new \stdClass()] as $value) {
            $result = $validator->validateValue($value, $constraint, 'amount');
            self::assertFalse($result->isValid());
            self::assertSame('numeric', $result->firstViolation()?->code);
            self::assertSame(Numeric::class, $result->firstViolation()->constraintClass);
        }
    }

    #[Test]
    public function numericSupportsCustomMessage(): void
    {
        $result = (new Validator())->validateValue('abc', new Numeric(message: '{{value}} is not numeric'));

        self::assertSame('abc is not numeric', $result->firstViolation()?->message);
    }

    #[Test]
    public function integerAcceptsIntegersIntegralFloatsAndIntegerStrings(): void
    {
        $validator = new Validator();
        $constraint = new Integer();

        self::assertTrue($validator->validateValue(null, $constraint)->isValid());

        foreach ([1, -5, 0, '42', '-7', '0', 2.0, -3.0, 1e3] as $value) {
            self::assertTrue($validator->validateValue($value, $constraint)->isValid());
        }

        foreach ([2.5, '2.0', ' 2', '2 ', '+2', 'abc', '', true, false, [], 1.1] as $value) {
            $result = $validator->validateValue($value, $constraint, 'quantity');
            self::assertFalse($result->isValid());
            self::assertSame('integer', $result->firstViolation()?->code);
            self::assertSame(Integer::class, $result->firstViolation()->constraintClass);
        }
    }

    #[Test]
    public function integerSupportsCustomMessage(): void
    {
        $result = (new Validator())->validateValue(2.5, new Integer(message: '{{value}} must be integer'));

        self::assertSame('2.5 must be integer', $result->firstViolation()?->message);
    }

    #[Test]
    public function positiveValidatesPositiveNumbersAndNumericStrings(): void
    {
        $validator = new Validator();
        $constraint = new Positive();

        self::assertTrue($validator->validateValue(null, $constraint)->isValid());

        foreach ([1, 0.1, '5', '0.01', 100] as $value) {
            self::assertTrue($validator->validateValue($value, $constraint)->isValid());
        }

        foreach ([0, 0.0, -1, '-2', '0', 'abc', '', true, []] as $value) {
            $result = $validator->validateValue($value, $constraint, 'price');
            self::assertFalse($result->isValid());
            self::assertSame('positive', $result->firstViolation()?->code);
            self::assertSame(Positive::class, $result->firstViolation()->constraintClass);
        }
    }

    #[Test]
    public function positiveSupportsAllowZeroAndCustomMessage(): void
    {
        $validator = new Validator();

        self::assertTrue($validator->validateValue(0, new Positive(allowZero: true))->isValid());
        self::assertFalse($validator->validateValue(-1, new Positive(allowZero: true))->isValid());
        self::assertFalse($validator->validateValue(0, new Positive())->isValid());

        $result = $validator->validateValue(
            -5,
            new Positive(message: 'Price {{value}} must be positive', allowZero: true),
        );
        self::assertSame('Price -5 must be positive', $result->firstViolation()?->message);
    }

    #[Test]
    public function booleanAcceptsSupportedRepresentations(): void
    {
        $validator = new Validator();
        $constraint = new Boolean();

        self::assertTrue($validator->validateValue(null, $constraint)->isValid());

        foreach ([true, false, 0, 1, '0', '1', 'true', 'false', 'TRUE', 'False'] as $value) {
            self::assertTrue($validator->validateValue($value, $constraint)->isValid());
        }

        foreach ([2, -1, 0.0, 1.0, 'yes', 'no', '2', '', [], new \stdClass()] as $value) {
            $result = $validator->validateValue($value, $constraint, 'active');
            self::assertFalse($result->isValid());
            self::assertSame('boolean', $result->firstViolation()?->code);
            self::assertSame(Boolean::class, $result->firstViolation()->constraintClass);
        }
    }

    #[Test]
    public function booleanSupportsCustomMessage(): void
    {
        $result = (new Validator())->validateValue('yes', new Boolean(message: '{{value}} is not boolean'));

        self::assertSame('yes is not boolean', $result->firstViolation()?->message);
    }

    #[Test]
    public function dateTimeValidatesStringsAndDateTimeInstances(): void
    {
        $validator = new Validator();
        $constraint = new DateTime();

        self::assertTrue($validator->validateValue(null, $constraint)->isValid());
        self::assertTrue($validator->validateValue('2024-02-29 12:30:00', $constraint)->isValid());
        self::assertTrue($validator->validateValue(new DateTimeImmutable('now'), $constraint)->isValid());

        foreach (['2023-02-29 12:30:00', '2024-01-01', '2024-01-01 10:00:00 extra', 'not a date', 123, []] as $value) {
            $result = $validator->validateValue($value, $constraint, 'createdAt');
            self::assertFalse($result->isValid());
            self::assertSame('datetime', $result->firstViolation()?->code);
            self::assertSame(DateTime::class, $result->firstViolation()->constraintClass);
        }
    }

    #[Test]
    public function dateTimeSupportsCustomFormatAndMessage(): void
    {
        $validator = new Validator();

        self::assertTrue($validator->validateValue('24.02.2024 12:00', new DateTime('d.m.Y H:i'))->isValid());
        self::assertFalse($validator->validateValue('2024-02-24 12:00', new DateTime('d.m.Y H:i'))->isValid());

        $result = $validator->validateValue(
            'bad',
            new DateTime('d.m.Y H:i', 'Value {{value}} must match {{format}}'),
        );
        self::assertSame('Value bad must match d.m.Y H:i', $result->firstViolation()?->message);
    }

    #[Test]
    public function uuidValidatesCanonicalUuidAndSkipsNull(): void
    {
        $validator = new Validator();
        $constraint = new Uuid();

        self::assertTrue($validator->validateValue(null, $constraint)->isValid());
        self::assertTrue($validator->validateValue('550e8400-e29b-41d4-a716-446655440000', $constraint)->isValid());
        self::assertTrue($validator->validateValue('550E8400-E29B-41D4-A716-446655440000', $constraint)->isValid());
        self::assertTrue($validator->validateValue('123e4567-e89b-12d3-a456-426614174000', $constraint)->isValid());

        foreach ([
            'not-a-uuid',
            '550e8400-e29b-41d4-a716-44665544000',
            '550e8400e29b41d4a716446655440000',
            '00000000-0000-0000-0000-000000000000',
            '550e8400-e29b-41d4-c716-446655440000',
            123,
            [],
        ] as $value) {
            $result = $validator->validateValue($value, $constraint, 'id');
            self::assertFalse($result->isValid());
            self::assertSame('uuid', $result->firstViolation()?->code);
            self::assertSame(Uuid::class, $result->firstViolation()->constraintClass);
        }
    }

    #[Test]
    public function uuidSupportsCustomMessage(): void
    {
        $result = (new Validator())->validateValue('bad', new Uuid(message: '{{value}} is not UUID'));

        self::assertSame('bad is not UUID', $result->firstViolation()?->message);
    }

    #[Test]
    public function countValidatesArraysAndCountableAndSkipsNull(): void
    {
        $validator = new Validator();
        $constraint = new Count(min: 1, max: 3);

        self::assertTrue($validator->validateValue(null, $constraint)->isValid());
        self::assertTrue($validator->validateValue([1], $constraint)->isValid());
        self::assertTrue($validator->validateValue([1, 2, 3], $constraint)->isValid());
        self::assertTrue($validator->validateValue(new ArrayObject([1, 2]), $constraint)->isValid());

        foreach ([[], [1, 2, 3, 4], new ArrayObject(), 'abc', 123, new \stdClass()] as $value) {
            $result = $validator->validateValue($value, $constraint, 'items');
            self::assertFalse($result->isValid());
            self::assertSame('count', $result->firstViolation()?->code);
            self::assertSame(Count::class, $result->firstViolation()->constraintClass);
        }
    }

    #[Test]
    public function countSupportsDefaultMinimumAndCustomMessage(): void
    {
        $validator = new Validator();

        self::assertTrue($validator->validateValue([], new Count())->isValid());
        self::assertFalse($validator->validateValue([], new Count(min: 1))->isValid());
        self::assertTrue($validator->validateValue(null, new Count(min: 1))->isValid());

        $result = $validator->validateValue(
            [],
            new Count(min: 1, max: 2, message: 'Need {{min}}-{{max}} items, got {{value}}'),
        );
        self::assertSame('Need 1-2 items, got []', $result->firstViolation()?->message);
    }

    #[Test]
    public function countRejectsInvalidConfiguration(): void
    {
        try {
            new Count(min: -1);
            self::fail('Expected exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new Count(min: 1, max: -1);
            self::fail('Expected exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        new Count(min: 5, max: 2);
    }

    #[Test]
    public function eachAppliesConstraintsToArrayElementsWithIndexedPaths(): void
    {
        $validator = new Validator();
        $constraint = new Each([new NotBlank(), new Length(min: 2, max: 5)]);

        self::assertTrue($validator->validateValue(['ab', 'cde'], $constraint, 'tags')->isValid());
        self::assertTrue($validator->validateValue([], $constraint, 'tags')->isValid());
        self::assertTrue($validator->validateValue(null, $constraint, 'tags')->isValid());

        $result = $validator->validateValue(['ab', '', 'abcdef'], $constraint, 'tags');
        self::assertFalse($result->isValid());
        self::assertSame(3, $result->count());
        self::assertTrue($result->hasViolation('tags[1]'));
        self::assertTrue($result->hasViolation('tags[2]'));
        self::assertSame('not_blank', $result->getViolations()[0]->code);
        self::assertSame('length', $result->getViolations()[1]->code);
        self::assertSame('length', $result->getViolations()[2]->code);
    }

    #[Test]
    public function eachSupportsAssociativeKeysAndIterables(): void
    {
        $validator = new Validator();
        $constraint = new Each([new NotBlank()]);

        $assoc = $validator->validateValue(['first' => 'ok', 'second' => ' '], $constraint, 'map');
        self::assertTrue($assoc->hasViolation('map[second]'));

        $generator = static function (): Generator {
            yield 0 => 'ok';
            yield 1 => null;
        };
        $result = $validator->validateValue($generator(), $constraint, 'items');
        self::assertTrue($result->hasViolation('items[1]'));
    }

    #[Test]
    public function eachRejectsNonIterableValues(): void
    {
        $validator = new Validator();
        $constraint = new Each([new NotBlank()]);

        foreach (['string', 123, true, new \stdClass()] as $value) {
            $result = $validator->validateValue($value, $constraint, 'field');
            self::assertFalse($result->isValid());
            self::assertSame('each', $result->firstViolation()?->code);
            self::assertSame(Each::class, $result->firstViolation()->constraintClass);
        }
    }

    #[Test]
    public function eachSupportsCustomMessageForNonIterable(): void
    {
        $result = (new Validator())->validateValue('abc', new Each([new NotBlank()], message: 'Bad items {{value}}'));

        self::assertSame('Bad items abc', $result->firstViolation()?->message);
    }

    #[Test]
    public function eachRejectsInvalidConstraints(): void
    {
        try {
            new Each([]);
            self::fail('Expected exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        new Each(['not-a-constraint']);
    }

    #[Test]
    public function validateValueRejectsInvalidConstraintArray(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Validator())->validateValue('value', ['not-a-constraint']);
    }

    #[Test]
    public function constraintsAreReusableAcrossValidations(): void
    {
        $validator = new Validator();
        $constraints = [new NotBlank(), new Length(min: 2, max: 5)];

        $result = $validator->validateValue('a', $constraints, 'name');
        self::assertFalse($result->isValid());
        self::assertSame('length', $result->firstViolation()?->code);

        self::assertTrue($validator->validateValue('abc', $constraints, 'name')->isValid());
    }
}
