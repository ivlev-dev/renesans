<?php

declare(strict_types=1);

namespace Renesans\Validation\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Validation\ValidationException;
use Renesans\Validation\ValidationResult;
use Renesans\Validation\Violation;

final class ValidationResultTest extends TestCase
{
    #[Test]
    public function violationExposesPropertiesAndGetters(): void
    {
        $violation = new Violation('address.street', 'Street is required', 'required', null, 'SomeConstraint');

        self::assertSame('address.street', $violation->propertyPath);
        self::assertSame('Street is required', $violation->message);
        self::assertSame('required', $violation->code);
        self::assertNull($violation->invalidValue);
        self::assertSame('SomeConstraint', $violation->constraintClass);
        self::assertSame('address.street', $violation->getPropertyPath());
        self::assertSame('Street is required', $violation->getMessage());
        self::assertSame('required', $violation->getCode());
        self::assertNull($violation->getInvalidValue());
        self::assertSame('SomeConstraint', $violation->getConstraintClass());
    }

    #[Test]
    public function emptyResultIsValid(): void
    {
        $result = new ValidationResult();

        self::assertTrue($result->isValid());
        self::assertSame([], $result->getViolations());
        self::assertSame([], $result->getErrors());
        self::assertNull($result->firstViolation());
        self::assertSame(0, $result->count());
        self::assertFalse($result->hasViolation('name'));
    }

    #[Test]
    public function resultExposesViolationsErrorsAndHelpers(): void
    {
        $first = new Violation('name', 'Name is required', 'required', null, 'Renesans\\Validation\\Attribute\\Required');
        $second = new Violation('email', 'Email is invalid', 'email', 'bad', 'Renesans\\Validation\\Attribute\\Email');
        $third = new Violation('name', 'Name is too short', 'length', 'a', 'Renesans\\Validation\\Attribute\\Length');

        $result = new ValidationResult([$first, $second, $third]);

        self::assertFalse($result->isValid());
        self::assertSame([$first, $second, $third], $result->getViolations());
        self::assertSame($first, $result->firstViolation());
        self::assertSame(3, $result->count());
        self::assertTrue($result->hasViolation('name'));
        self::assertTrue($result->hasViolation('email'));
        self::assertFalse($result->hasViolation('address'));
        self::assertSame(
            [
                'name' => ['Name is required', 'Name is too short'],
                'email' => ['Email is invalid'],
            ],
            $result->getErrors(),
        );
        self::assertSame($result->getErrors(), $result->errors());
        self::assertSame($result->getErrors(), $result->toArray());
    }

    #[Test]
    public function resultRejectsNonViolationItems(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ValidationResult(['not-a-violation']);
    }

    #[Test]
    public function exceptionFormatsDefaultMessageAndExposesResult(): void
    {
        $result = new ValidationResult([
            new Violation('name', 'Name is required', 'required'),
        ]);

        $exception = new ValidationException($result);

        self::assertSame('Validation failed with 1 violation', $exception->getMessage());
        self::assertSame($result, $exception->getResult());
        self::assertSame($result->getViolations(), $exception->getViolations());
        self::assertSame($result->getErrors(), $exception->getErrors());
        self::assertSame($result->getErrors(), $exception->errors());
        self::assertSame($result->getErrors(), $exception->toArray());
    }

    #[Test]
    public function exceptionPluralizesMultipleViolations(): void
    {
        $result = new ValidationResult([
            new Violation('name', 'Name is required', 'required'),
            new Violation('email', 'Email is invalid', 'email'),
        ]);

        $exception = new ValidationException($result);

        self::assertSame('Validation failed with 2 violations', $exception->getMessage());
    }

    #[Test]
    public function exceptionUsesCustomMessage(): void
    {
        $result = new ValidationResult([
            new Violation('name', 'Name is required', 'required'),
        ]);

        $exception = new ValidationException($result, 'Custom failure');

        self::assertSame('Custom failure', $exception->getMessage());
        self::assertSame($result, $exception->getResult());
    }
}
