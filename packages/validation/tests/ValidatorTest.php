<?php

declare(strict_types=1);

namespace Renesans\Validation\Tests;

require_once __DIR__ . '/Fixtures/Fixtures.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Reflection\ReflectionCache;
use Renesans\Validation\Attribute\Each;
use Renesans\Validation\Attribute\NotBlank;
use Renesans\Validation\Attribute\Valid;
use Renesans\Validation\Tests\Fixtures\Address;
use Renesans\Validation\Tests\Fixtures\ChildEntity;
use Renesans\Validation\Tests\Fixtures\ClassLevelDto;
use Renesans\Validation\Tests\Fixtures\CycleNode;
use Renesans\Validation\Tests\Fixtures\GroupedDto;
use Renesans\Validation\Tests\Fixtures\Item;
use Renesans\Validation\Tests\Fixtures\Items;
use Renesans\Validation\Tests\Fixtures\NotEqualTo;
use Renesans\Validation\Tests\Fixtures\UninitializedDto;
use Renesans\Validation\Tests\Fixtures\User;
use Renesans\Validation\ValidationException;
use Renesans\Validation\Validator;

final class ValidatorTest extends TestCase
{
    #[Test]
    public function validUserProducesNoViolations(): void
    {
        $user = new User(
            name: 'Alice',
            email: 'alice@example.com',
            age: 30,
            address: new Address('Main Street', '12345'),
        );

        $result = (new Validator())->validate($user);

        self::assertTrue($result->isValid());
        self::assertSame(0, $result->count());
        self::assertSame([], $result->getErrors());
    }

    #[Test]
    public function validatorCollectsPropertyViolationsWithNestedPaths(): void
    {
        $user = new User(
            name: null,
            email: 'invalid-email',
            age: 200,
            address: new Address('', '1'),
        );

        $result = (new Validator())->validate($user);

        self::assertFalse($result->isValid());
        self::assertSame(5, $result->count());
        self::assertSame(
            [
                'name' => ['This value is required.'],
                'email' => ['This value is not a valid email address.'],
                'age' => ['This value must be between 0 and 150.'],
                'address.street' => ['This value must not be blank.'],
                'address.zip' => ['This value must be between 2 and 10 characters long.'],
            ],
            $result->getErrors(),
        );
    }

    #[Test]
    public function validatorHandlesEachAttributeOnProperty(): void
    {
        $valid = new Items([new Item('ok')], ['ab', 'cde']);
        self::assertTrue((new Validator())->validate($valid)->isValid());

        $invalid = new Items(
            items: [new Item('ok'), new Item('')],
            tags: ['ok', 'x', 'a'],
        );
        $result = (new Validator())->validate($invalid);

        self::assertFalse($result->isValid());
        self::assertTrue($result->hasViolation('items[1].name'));
        self::assertTrue($result->hasViolation('tags[1]'));
        self::assertTrue($result->hasViolation('tags[2]'));
        self::assertSame(3, $result->count());
    }

    #[Test]
    public function validMarkerRecursivelyValidatesArrayElements(): void
    {
        $dtos = [
            new User(name: 'Alice'),
            new User(name: null),
        ];

        $result = (new Validator())->validateValue($dtos, new Valid(), 'users');

        self::assertFalse($result->isValid());
        self::assertTrue($result->hasViolation('users[1].name'));
    }

    #[Test]
    public function validMarkerOnPropertySkipsScalarsAndNulls(): void
    {
        $items = new Items([], []);
        self::assertTrue((new Validator())->validate($items)->isValid());

        $address = new Address('Main', '12345');
        $user = new User(name: 'Alice', address: $address);
        self::assertTrue((new Validator())->validate($user)->isValid());
    }

    #[Test]
    public function eachAppliesConstraintsToObjectsAndScalars(): void
    {
        $validator = new Validator();
        $constraint = new Each([new NotBlank()]);

        $result = $validator->validateValue([new \stdClass(), '', 0, null], $constraint, 'rows');

        self::assertFalse($result->isValid());
        self::assertSame(2, $result->count());
        self::assertTrue($result->hasViolation('rows[1]'));
        self::assertTrue($result->hasViolation('rows[3]'));
    }

    #[Test]
    public function groupsLimitValidationOfAnnotatedProperties(): void
    {
        $validator = new Validator();
        $dto = new GroupedDto(name: null, nickname: null, always: null, repeated: null);

        $all = $validator->validate($dto);
        self::assertSame(4, $all->count());
        self::assertTrue($all->hasViolation('name'));
        self::assertTrue($all->hasViolation('nickname'));
        self::assertTrue($all->hasViolation('always'));
        self::assertTrue($all->hasViolation('repeated'));

        $empty = $validator->validate($dto, []);
        self::assertSame(4, $empty->count());

        $create = $validator->validate($dto, ['create']);
        self::assertSame(3, $create->count());
        self::assertTrue($create->hasViolation('name'));
        self::assertTrue($create->hasViolation('always'));
        self::assertTrue($create->hasViolation('repeated'));
        self::assertFalse($create->hasViolation('nickname'));

        $update = $validator->validate($dto, ['update']);
        self::assertSame(2, $update->count());
        self::assertTrue($update->hasViolation('nickname'));
        self::assertTrue($update->hasViolation('always'));
        self::assertFalse($update->hasViolation('name'));
        self::assertFalse($update->hasViolation('repeated'));

        $admin = $validator->validate($dto, ['admin']);
        self::assertSame(2, $admin->count());
        self::assertTrue($admin->hasViolation('always'));
        self::assertTrue($admin->hasViolation('repeated'));
        self::assertFalse($admin->hasViolation('name'));
        self::assertFalse($admin->hasViolation('nickname'));

        $createUpdate = $validator->validate($dto, ['create', 'update']);
        self::assertSame(4, $createUpdate->count());
    }

    #[Test]
    public function groupsAllowValidDtoToPass(): void
    {
        $validator = new Validator();
        $dto = new GroupedDto(name: 'Alice', nickname: null, always: 'yes', repeated: 'r');

        self::assertTrue($validator->validate($dto, ['create'])->isValid());
        self::assertFalse($validator->validate($dto, ['update'])->isValid());
    }

    #[Test]
    public function uninitializedTypedPropertiesAreTreatedAsNull(): void
    {
        $dto = new UninitializedDto();

        $result = (new Validator())->validate($dto);

        self::assertFalse($result->isValid());
        self::assertTrue($result->hasViolation('name'));
        self::assertTrue($result->hasViolation('required'));
        self::assertSame('not_blank', $result->getViolations()[0]->code);
        self::assertSame('required', $result->getViolations()[1]->code);
    }

    #[Test]
    public function inheritedPropertiesAreValidatedAndStaticPropertiesIgnored(): void
    {
        $validator = new Validator();
        $entity = new ChildEntity();

        $result = $validator->validate($entity);

        self::assertFalse($result->isValid());
        self::assertSame(2, $result->count());
        self::assertTrue($result->hasViolation('id'));
        self::assertTrue($result->hasViolation('label'));
        self::assertFalse($result->hasViolation('ignored'));
        self::assertFalse($result->hasViolation('contact'));

        $invalidContact = new ChildEntity(id: '1', label: 'ok', contact: 'bad');
        $contactResult = $validator->validate($invalidContact);
        self::assertFalse($contactResult->isValid());
        self::assertTrue($contactResult->hasViolation('contact'));
        self::assertSame(1, $contactResult->count());
    }

    #[Test]
    public function cyclesInValidAreProtected(): void
    {
        $node1 = new CycleNode('first');
        $node2 = new CycleNode(null);
        $node1->next = $node2;
        $node2->next = $node1;

        $result = (new Validator())->validate($node1);

        self::assertFalse($result->isValid());
        self::assertSame(1, $result->count());
        self::assertTrue($result->hasViolation('next.label'));

        $self = new CycleNode('self');
        $self->next = $self;
        self::assertTrue((new Validator())->validate($self)->isValid());
    }

    #[Test]
    public function customPropertyConstraintsAreReadRepeatedlyAndWithNewInstance(): void
    {
        $validator = new Validator();

        $valid = new ClassLevelDto(name: 'Alice', role: null);
        self::assertTrue($validator->validate($valid)->isValid());

        $first = $validator->validate(new ClassLevelDto(name: 'Alice', role: 'admin'));
        self::assertFalse($first->isValid());
        self::assertSame(1, $first->count());
        $violation = $first->firstViolation();
        self::assertNotNull($violation);
        self::assertSame('role', $violation->propertyPath);
        self::assertSame('not_equal', $violation->code);
        self::assertSame('This value is forbidden.', $violation->message);
        self::assertSame(NotEqualTo::class, $violation->constraintClass);

        $second = $validator->validate(new ClassLevelDto(name: 'Alice', role: 'superuser'));
        self::assertFalse($second->isValid());
        self::assertSame(1, $second->count());
        self::assertSame('Role is not allowed.', $second->firstViolation()?->message);
    }

    #[Test]
    public function classLevelConstraintsAreExecuted(): void
    {
        $validator = new Validator();

        $forbidden = $validator->validate(new ClassLevelDto(name: 'reserved', role: null));
        self::assertFalse($forbidden->isValid());
        self::assertSame(1, $forbidden->count());
        $violation = $forbidden->firstViolation();
        self::assertNotNull($violation);
        self::assertSame('', $violation->propertyPath);
        self::assertSame('no_forbidden_name', $violation->code);
        self::assertSame('Object name "reserved" is forbidden.', $violation->message);

        $root = $validator->validate(new ClassLevelDto(name: 'root', role: null));
        self::assertFalse($root->isValid());
        self::assertSame(1, $root->count());

        $blank = $validator->validate(new ClassLevelDto(name: '', role: null));
        self::assertFalse($blank->isValid());
        self::assertSame(1, $blank->count());
        self::assertSame('name', $blank->firstViolation()?->propertyPath);
    }

    #[Test]
    public function validateOrThrowReturnsForValidAndThrowsForInvalid(): void
    {
        $validator = new Validator();
        $valid = new User(name: 'Alice', email: 'alice@example.com');
        $validator->validateOrThrow($valid);
        self::addToAssertionCount(1);

        try {
            $validator->validateOrThrow(new User(name: null, email: 'bad'));
            self::fail('Expected ValidationException');
        } catch (ValidationException $exception) {
            self::assertSame('Validation failed with 2 violations', $exception->getMessage());
            self::assertFalse($exception->getResult()->isValid());
            self::assertCount(2, $exception->getViolations());
            self::assertSame(
                [
                    'name' => ['This value is required.'],
                    'email' => ['This value is not a valid email address.'],
                ],
                $exception->getErrors(),
            );
        }
    }

    #[Test]
    public function validateOrThrowRespectsGroups(): void
    {
        $validator = new Validator();
        $dto = new GroupedDto(name: 'Alice', nickname: null, always: 'yes', repeated: 'r');

        $validator->validateOrThrow($dto, ['create']);
        self::addToAssertionCount(1);

        $this->expectException(ValidationException::class);
        $validator->validateOrThrow($dto, ['update']);
    }

    #[Test]
    public function repeatedValidationsDoNotAccumulateViolations(): void
    {
        $validator = new Validator(new ReflectionCache());
        $user = new User(name: null, email: 'bad');

        $first = $validator->validate($user);
        $second = $validator->validate($user);

        self::assertSame(2, $first->count());
        self::assertSame($first->count(), $second->count());
        self::assertSame($first->getErrors(), $second->getErrors());
    }

    #[Test]
    public function usesProvidedReflectionCacheAndSharesMetadataBetweenInstances(): void
    {
        $reflection = new ReflectionCache();
        $first = new Validator($reflection);
        $user = new User(name: null, email: 'bad');

        $result = $first->validate($user);
        self::assertSame(2, $result->count());
        $countAfterFirst = $reflection->getMemoryCount();
        self::assertGreaterThan(0, $countAfterFirst);

        $second = new Validator($reflection);
        $again = $second->validate($user);
        self::assertSame($result->getErrors(), $again->getErrors());
        self::assertSame($countAfterFirst, $reflection->getMemoryCount());
    }

    #[Test]
    public function validateValueHandlesSingleConstraintAndPath(): void
    {
        $validator = new Validator();

        $single = $validator->validateValue('', new NotBlank(), 'title');
        self::assertFalse($single->isValid());
        self::assertTrue($single->hasViolation('title'));
        self::assertSame('title', $single->firstViolation()?->propertyPath);

        $valid = $validator->validateValue('ok', new NotBlank(), 'title');
        self::assertTrue($valid->isValid());
    }
}
