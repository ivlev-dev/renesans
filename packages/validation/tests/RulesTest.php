<?php

declare(strict_types=1);

namespace Renesans\Validation\Tests;

require_once __DIR__ . '/Fixtures/RuleFixtures.php';

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Validation\Attribute\Confirmed;
use Renesans\Validation\Attribute\Different;
use Renesans\Validation\Attribute\Email;
use Renesans\Validation\Attribute\Exists;
use Renesans\Validation\Attribute\In;
use Renesans\Validation\Attribute\NotIn;
use Renesans\Validation\Attribute\RequiredIf;
use Renesans\Validation\Attribute\Same;
use Renesans\Validation\Attribute\Unique;
use Renesans\Validation\Tests\Fixtures\ComparisonDto;
use Renesans\Validation\Tests\Fixtures\MemoryPresenceChecker;
use Renesans\Validation\Tests\Fixtures\ProfileWrapper;
use Renesans\Validation\Tests\Fixtures\UserRecordDto;
use Renesans\Validation\Validator;

final class RulesTest extends TestCase
{
    #[Test]
    public function inAndNotInValidateChoicesWithStrictModeAndNullSkip(): void
    {
        $validator = new Validator();
        $in = new In(['draft', 'published', 1]);
        $notIn = new NotIn(['admin', 'root']);

        self::assertTrue($validator->validateValue(null, $in)->isValid());
        self::assertTrue($validator->validateValue(null, $notIn)->isValid());
        self::assertTrue($validator->validateValue('draft', $in)->isValid());
        self::assertTrue($validator->validateValue(1, $in)->isValid());
        self::assertFalse($validator->validateValue('1', $in)->isValid());
        self::assertTrue($validator->validateValue('1', new In(['1']))->isValid());
        self::assertTrue($validator->validateValue('user', $notIn)->isValid());
        self::assertFalse($validator->validateValue('admin', $notIn)->isValid());

        $inResult = $validator->validateValue('bad', $in, 'status');
        self::assertSame('in', $inResult->firstViolation()?->code);
        self::assertSame(In::class, $inResult->firstViolation()->constraintClass);
        self::assertSame('This value is not in the allowed list.', $inResult->firstViolation()->message);

        $notInResult = $validator->validateValue('root', $notIn, 'role');
        self::assertSame('not_in', $notInResult->firstViolation()?->code);
        self::assertSame(NotIn::class, $notInResult->firstViolation()->constraintClass);
    }

    #[Test]
    public function inAndNotInSupportCustomMessagesAndRejectEmptyLists(): void
    {
        $validator = new Validator();

        $result = $validator->validateValue(
            'x',
            new In(['a', 'b'], message: 'Allowed {{choices}}, got {{value}}'),
            'letter',
        );
        self::assertSame('Allowed a, b, got x', $result->firstViolation()?->message);

        $invalidFactories = [
            static fn (): object => new In([]),
            static fn (): object => new NotIn([]),
            static fn (): object => new Exists('', 'email'),
            static fn (): object => new Exists('users', ''),
            static fn (): object => new Unique('', 'email'),
            static fn (): object => new Unique('users', ''),
            static fn (): object => new Same(''),
            static fn (): object => new Different(''),
            static fn (): object => new RequiredIf(''),
        ];

        foreach ($invalidFactories as $factory) {
            try {
                $factory();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function requiredIfChecksSiblingCondition(): void
    {
        $validator = new Validator();

        $required = $validator->validate(new ComparisonDto(role: 'admin', token: null));
        self::assertTrue($required->hasViolation('token'));
        self::assertSame('required_if', $required->firstViolation()?->code);

        $notRequired = $validator->validate(new ComparisonDto(role: 'user', token: null));
        self::assertFalse($notRequired->hasViolation('token'));

        $provided = $validator->validate(new ComparisonDto(role: 'admin', token: 'secret'));
        self::assertFalse($provided->hasViolation('token'));
    }

    #[Test]
    public function confirmedComparesWithConfirmationField(): void
    {
        $validator = new Validator();

        $valid = $validator->validate(new ComparisonDto(
            password: 'secret',
            password_confirmation: 'secret',
        ));
        self::assertFalse($valid->hasViolation('password'));

        $mismatch = $validator->validate(new ComparisonDto(
            password: 'secret',
            password_confirmation: 'other',
        ));
        self::assertTrue($mismatch->hasViolation('password'));
        self::assertSame('confirmed', $mismatch->firstViolation()?->code);

        $missing = $validator->validate(new ComparisonDto(password: 'secret'));
        self::assertTrue($missing->hasViolation('password'));
    }

    #[Test]
    public function sameDifferentAndNestedComparisonsResolveRelativeFields(): void
    {
        $validator = new Validator();

        $valid = $validator->validate(new ComparisonDto(
            password: 'secret',
            password_confirmation: 'secret',
            repeat: 'secret',
            email: 'a@example.com',
            backupEmail: 'b@example.com',
        ));
        self::assertFalse($valid->hasViolation('repeat'));
        self::assertFalse($valid->hasViolation('backupEmail'));

        $invalid = $validator->validate(new ComparisonDto(
            password: 'secret',
            password_confirmation: 'secret',
            repeat: 'other',
            email: 'a@example.com',
            backupEmail: 'a@example.com',
        ));
        self::assertTrue($invalid->hasViolation('repeat'));
        self::assertTrue($invalid->hasViolation('backupEmail'));
        self::assertSame(
            [
                'repeat' => ['This value must match the value of password.'],
                'backupEmail' => ['This value must be different from email.'],
            ],
            $invalid->getErrors(),
        );

        $nested = $validator->validate(new ProfileWrapper(new ComparisonDto(
            password: 'secret',
            password_confirmation: 'secret',
            repeat: 'secret',
        )));
        self::assertTrue($nested->isValid());

        $nestedInvalid = $validator->validate(new ProfileWrapper(new ComparisonDto(
            password: 'secret',
            password_confirmation: 'bad',
            repeat: 'bad',
        )));
        self::assertTrue($nestedInvalid->hasViolation('profile.password'));
        self::assertTrue($nestedInvalid->hasViolation('profile.repeat'));
    }

    #[Test]
    public function nullableSkipsOtherConstraintsWhenValueIsNull(): void
    {
        $validator = new Validator();

        $valid = $validator->validate(new ComparisonDto(optionalEmail: null));
        self::assertFalse($valid->hasViolation('optionalEmail'));

        $invalid = $validator->validate(new ComparisonDto(optionalEmail: 'not-an-email'));
        self::assertTrue($invalid->hasViolation('optionalEmail'));
        self::assertSame(Email::class, $invalid->firstViolation()?->constraintClass);
    }

    #[Test]
    public function existsAndUniqueUseConfiguredPresenceChecker(): void
    {
        $checker = new MemoryPresenceChecker([
            ['id' => 1, 'email' => 'existing@example.com'],
            ['id' => 2, 'email' => 'second@example.com'],
        ]);
        $validator = new Validator(presenceChecker: $checker);

        $valid = $validator->validate(new UserRecordDto(
            email: 'existing@example.com',
            newEmail: 'fresh@example.com',
            editEmail: 'existing@example.com',
            id: 1,
        ));

        self::assertTrue($valid->isValid());
        self::assertCount(3, $checker->calls);
        self::assertSame(
            [
                'resource' => 'users',
                'column' => 'email',
                'value' => 'existing@example.com',
                'ignoreColumn' => null,
                'ignoreValue' => null,
            ],
            $checker->calls[0],
        );
        self::assertSame('id', $checker->calls[2]['ignoreColumn']);
        self::assertSame(1, $checker->calls[2]['ignoreValue']);

        $invalid = $validator->validate(new UserRecordDto(
            email: 'missing@example.com',
            newEmail: 'existing@example.com',
            editEmail: 'existing@example.com',
            id: 2,
        ));

        self::assertFalse($invalid->isValid());
        self::assertSame(3, $invalid->count());
        self::assertTrue($invalid->hasViolation('email'));
        self::assertTrue($invalid->hasViolation('newEmail'));
        self::assertTrue($invalid->hasViolation('editEmail'));
        self::assertSame('exists', $invalid->getViolations()[0]->code);
        self::assertSame('unique', $invalid->getViolations()[1]->code);
        self::assertSame('unique', $invalid->getViolations()[2]->code);
        self::assertSame('This value does not exist.', $invalid->getViolations()[0]->message);
        self::assertSame('This value has already been taken.', $invalid->getViolations()[1]->message);
    }

    #[Test]
    public function callablePresenceCheckerIsSupported(): void
    {
        $calls = [];
        $validator = new Validator(presenceChecker: static function (
            string $resource,
            string $column,
            mixed $value,
            ?string $ignoreColumn = null,
            mixed $ignoreValue = null,
        ) use (&$calls): bool {
            $calls[] = [$resource, $column, $value, $ignoreColumn, $ignoreValue];

            return $value === 'taken';
        });

        $result = $validator->validate(new UserRecordDto(newEmail: 'taken'));
        self::assertTrue($result->hasViolation('newEmail'));
        self::assertSame('unique', $result->firstViolation()?->code);
        self::assertSame([['users', 'email', 'taken', null, null]], $calls);
    }

    #[Test]
    public function dbRulesWithoutCheckerFailFast(): void
    {
        $validator = new Validator();

        foreach ([new Exists('users', 'email'), new Unique('users', 'email')] as $constraint) {
            try {
                $validator->validateValue('x', $constraint);
                self::fail('Expected LogicException');
            } catch (LogicException) {
                self::addToAssertionCount(1);
            }
        }

        try {
            $constraints = [
                new Confirmed(),
                new Same('field'),
                new Different('field'),
                new RequiredIf('field'),
            ];
            self::assertCount(4, $constraints);
        } catch (InvalidArgumentException) {
            self::fail('Valid constraints must not throw');
        }
    }
}
