<?php

declare(strict_types=1);

namespace Renesans\Validation\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Validation\ValidationContext;

final class ValidationContextTest extends TestCase
{
    #[Test]
    public function contextStoresRootGroupsAndViolations(): void
    {
        $root = new \stdClass();
        $context = new ValidationContext($root, ['create']);

        self::assertSame($root, $context->getRoot());
        self::assertSame(['create'], $context->getGroups());
        self::assertSame([], $context->getViolations());

        $context->addViolation('name', 'Name is required', 'required', null, 'Constraint');

        $violations = $context->getViolations();
        self::assertCount(1, $violations);
        self::assertSame('name', $violations[0]->propertyPath);
        self::assertSame('Name is required', $violations[0]->message);
        self::assertSame('required', $violations[0]->code);
        self::assertNull($violations[0]->invalidValue);
        self::assertSame('Constraint', $violations[0]->constraintClass);
    }

    #[Test]
    public function groupsAreActiveWhenContextHasNoGroups(): void
    {
        $context = new ValidationContext(null);

        self::assertNull($context->getGroups());
        self::assertTrue($context->isGroupActive());
        self::assertTrue($context->isGroupActive('create'));

        $emptyGroups = new ValidationContext(null, []);
        self::assertTrue($emptyGroups->isGroupActive());
        self::assertTrue($emptyGroups->isGroupActive('create'));
    }

    #[Test]
    public function groupActivityMatchesContextGroups(): void
    {
        $context = new ValidationContext(null, ['create', 'admin']);

        self::assertTrue($context->isGroupActive('create'));
        self::assertTrue($context->isGroupActive('admin'));
        self::assertTrue($context->isGroupActive('update', 'create'));
        self::assertFalse($context->isGroupActive('update'));
        self::assertFalse($context->isGroupActive('update', 'delete'));
    }
}
