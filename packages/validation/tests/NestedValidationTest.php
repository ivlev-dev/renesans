<?php

declare(strict_types=1);

namespace Renesans\Validation\Tests;

require_once __DIR__ . '/Fixtures/RuleFixtures.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Validation\Tests\Fixtures\GroupedRuleCollection;
use Renesans\Validation\Tests\Fixtures\GroupedRuleItem;
use Renesans\Validation\Tests\Fixtures\RuleItem;
use Renesans\Validation\Tests\Fixtures\RuleOrder;
use Renesans\Validation\Validator;

final class NestedValidationTest extends TestCase
{
    #[Test]
    public function eachValidRecursivelyValidatesNestedDto(): void
    {
        $order = new RuleOrder(items: [
            new RuleItem('first'),
            new RuleItem(null),
        ]);

        $result = (new Validator())->validate($order);

        self::assertFalse($result->isValid());
        self::assertSame(1, $result->count());
        self::assertTrue($result->hasViolation('items[1].name'));
        self::assertSame(
            ['items[1].name' => ['This value must not be blank.']],
            $result->getErrors(),
        );
    }

    #[Test]
    public function eachValidRecursivelyValidatesNestedLists(): void
    {
        $order = new RuleOrder(matrix: [
            [new RuleItem('ok'), new RuleItem('')],
            [new RuleItem(null)],
        ]);

        $result = (new Validator())->validate($order);

        self::assertFalse($result->isValid());
        self::assertSame(2, $result->count());
        self::assertTrue($result->hasViolation('matrix[0][1].name'));
        self::assertTrue($result->hasViolation('matrix[1][0].name'));
    }

    #[Test]
    public function validRecursivelyValidatesNestedListsOfObjects(): void
    {
        $order = new RuleOrder(validItems: [
            [new RuleItem('ok')],
            [new RuleItem(null)],
        ]);

        $result = (new Validator())->validate($order);

        self::assertFalse($result->isValid());
        self::assertTrue($result->hasViolation('validItems[1][0].name'));
    }

    #[Test]
    public function eachValidRespectsGroupsInsideNestedDto(): void
    {
        $validator = new Validator();
        $collection = new GroupedRuleCollection([
            new GroupedRuleItem(name: null, nickname: null),
        ]);

        $all = $validator->validate($collection);
        self::assertSame(2, $all->count());
        self::assertTrue($all->hasViolation('items[0].name'));
        self::assertTrue($all->hasViolation('items[0].nickname'));

        $create = $validator->validate($collection, ['create']);
        self::assertSame(1, $create->count());
        self::assertTrue($create->hasViolation('items[0].name'));
        self::assertFalse($create->hasViolation('items[0].nickname'));

        $update = $validator->validate($collection, ['update']);
        self::assertSame(1, $update->count());
        self::assertTrue($update->hasViolation('items[0].nickname'));
        self::assertFalse($update->hasViolation('items[0].name'));
    }

    #[Test]
    public function eachCombinesScalarConstraintsWithNestedValid(): void
    {
        $validator = new Validator();
        $constraint = new \Renesans\Validation\Attribute\Each([
            new \Renesans\Validation\Attribute\NotBlank(),
            new \Renesans\Validation\Attribute\Valid(),
        ]);

        $valid = $validator->validateValue([new RuleItem('ok')], $constraint, 'rows');
        self::assertTrue($valid->isValid());

        $invalid = $validator->validateValue([new RuleItem(null), null], $constraint, 'rows');
        self::assertFalse($invalid->isValid());
        self::assertTrue($invalid->hasViolation('rows[0].name'));
        self::assertTrue($invalid->hasViolation('rows[1]'));
    }
}
