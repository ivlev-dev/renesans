<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use PHPUnit\Framework\TestCase;
use Renesans\Serializer\Exception\MappingException;
use Renesans\Serializer\Internal\DenormalizerDateTimeConverter;
use Renesans\Serializer\Internal\DenormalizerEnumConverter;
use Renesans\Serializer\Internal\DenormalizerHydrator;
use Renesans\Serializer\Internal\DenormalizerMetadataFactory;
use Renesans\Serializer\Internal\DenormalizerProperty;
use Renesans\Serializer\Internal\DenormalizerScalarConverter;
use Renesans\Serializer\Internal\DenormalizerTypeResolver;
use Renesans\Serializer\Internal\DenormalizerValueConverter;
use Renesans\Serializer\Tests\Fixtures\AddressDto;
use Renesans\Serializer\Tests\Fixtures\DateTimeDto;
use Renesans\Serializer\Tests\Fixtures\EnumCollectionDto;
use Renesans\Serializer\Tests\Fixtures\OrderDto;
use Renesans\Serializer\Tests\Fixtures\OrderItemDto;
use Renesans\Serializer\Tests\Fixtures\PriorityEnum;
use Renesans\Serializer\Tests\Fixtures\PrivateDto;
use Renesans\Serializer\Tests\Fixtures\ReadonlyDto;
use Renesans\Serializer\Tests\Fixtures\StatusEnum;
use Renesans\Serializer\Tests\Fixtures\TagDto;
use Renesans\Serializer\Tests\Fixtures\UserDto;
use Renesans\Serializer\Tests\Fixtures\XmlNoteDto;
use Renesans\Serializer\Tests\Fixtures\XmlOrderDto;
use Renesans\Serializer\Tests\Fixtures\XmlUserDto;
use RuntimeException;
use Stringable;

final class DenormalizerInternalComponentsTest extends TestCase
{
    public function testTypeResolverDescribesReflectionTypes(): void
    {
        $resolver = new DenormalizerTypeResolver();

        $intProperty = $this->property(InternalTypesDto::class, 'intValue');
        $int = $resolver->describeType($intProperty->getType(), $intProperty);
        self::assertSame(['kind' => 'int', 'typeName' => null, 'allowsNull' => false, 'dateTarget' => null], $int);

        $nullableProperty = $this->property(InternalTypesDto::class, 'nullable');
        $nullable = $resolver->describeType($nullableProperty->getType(), $nullableProperty);
        self::assertSame('string', $nullable['kind']);
        self::assertTrue($nullable['allowsNull']);

        $unionProperty = $this->property(InternalTypesDto::class, 'union');
        $union = $resolver->describeType($unionProperty->getType(), $unionProperty);
        self::assertSame('union', $union['kind']);
        self::assertFalse($union['allowsNull']);

        $intersectionProperty = $this->property(InternalTypesDto::class, 'intersection');
        $intersection = $resolver->describeType($intersectionProperty->getType(), $intersectionProperty);
        self::assertSame('intersection', $intersection['kind']);

        $enumProperty = $this->property(InternalTypesDto::class, 'enum');
        $enum = $resolver->describeType($enumProperty->getType(), $enumProperty);
        self::assertSame('enum', $enum['kind']);
        self::assertSame(StatusEnum::class, $enum['typeName']);

        $dateProperty = $this->property(InternalTypesDto::class, 'date');
        $date = $resolver->describeType($dateProperty->getType(), $dateProperty);
        self::assertSame('date', $date['kind']);
        self::assertSame(DateTimeImmutable::class, $date['dateTarget']);

        $dtoProperty = $this->property(InternalTypesDto::class, 'dto');
        self::assertSame('class', $resolver->describeType($dtoProperty->getType(), $dtoProperty)['kind']);

        $interfaceProperty = $this->property(InternalTypesDto::class, 'interfaceValue');
        self::assertSame('interface', $resolver->describeType($interfaceProperty->getType(), $interfaceProperty)['kind']);

        $mixedProperty = $this->property(InternalTypesDto::class, 'mixedValue');
        $mixed = $resolver->describeType($mixedProperty->getType(), $mixedProperty);
        self::assertSame('mixed', $mixed['kind']);
        self::assertTrue($mixed['allowsNull']);

        $selfProperty = $this->property(InternalTypesDto::class, 'selfValue');
        $self = $resolver->describeType($selfProperty->getType(), $selfProperty);
        self::assertSame('class', $self['kind']);
        self::assertSame(InternalTypesDto::class, $self['typeName']);

        $parentProperty = $this->property(InternalChildDto::class, 'parentValue');
        $parent = $resolver->describeType($parentProperty->getType(), $parentProperty);
        self::assertSame('class', $parent['kind']);
        self::assertSame(InternalBaseDto::class, $parent['typeName']);

        self::assertSame(DateTimeImmutable::class, $resolver->resolveDateTimeClass(DateTimeInterface::class));
        self::assertSame(DateTime::class, $resolver->resolveDateTimeClass(DateTime::class));
        self::assertSame(InternalMutableDate::class, $resolver->resolveDateTimeClass(InternalMutableDate::class));
        self::assertTrue($resolver->allowsNull(null));
        self::assertTrue($resolver->allowsNull($nullableProperty->getType()));
        self::assertFalse($resolver->allowsNull($intProperty->getType()));
    }

    public function testScalarEnumAndDateTimeHelpersDirectly(): void
    {
        $scalars = new DenormalizerScalarConverter();
        self::assertSame(42, $scalars->convertInt('42', 'field'));
        self::assertSame(1.5, $scalars->convertFloat('1.5', 'field'));
        self::assertSame('7', $scalars->convertString(7, 'field'));
        self::assertTrue($scalars->convertBool('true', 'field'));
        self::assertFalse($scalars->convertLiteralBool('0', false, 'field'));

        $enums = new DenormalizerEnumConverter($scalars);
        self::assertSame(StatusEnum::Archived, $enums->convert('archived', StatusEnum::class, 'status'));
        self::assertSame(PriorityEnum::High, $enums->convert('10', PriorityEnum::class, 'priority'));

        $dates = new DenormalizerDateTimeConverter(new DenormalizerTypeResolver());
        $parsed = $dates->convert('2024-02-03', DateTimeImmutable::class, 'date', null);
        self::assertSame('2024-02-03', $parsed->format('Y-m-d'));
        $formatted = $dates->convertPrepared('03/02/2024', DateTimeImmutable::class, 'date', 'd/m/Y');
        self::assertSame('2024-02-03', $formatted->format('Y-m-d'));
        self::assertInstanceOf(
            DateTime::class,
            $dates->convertPrepared(new DateTimeImmutable('2024-02-03T00:00:00+00:00'), DateTime::class, 'date', null),
        );
    }

    public function testMetadataFactoryBuildsCachedPlansWithAttributes(): void
    {
        $types = new DenormalizerTypeResolver();
        $factory = new DenormalizerMetadataFactory($types);

        $metadata = $factory->metadataFor(UserDto::class);
        self::assertSame($metadata, $factory->metadataFor(UserDto::class, 'nested'));

        $name = $this->plan($metadata, 'name');
        self::assertSame('user_name', $name->key);
        self::assertSame('string', $name->kind);
        self::assertTrue($name->directAssign);
        self::assertFalse($name->allowsNull);

        $email = $this->plan($metadata, 'email');
        self::assertSame('email_address', $email->key);
        self::assertTrue($email->allowsNull);

        $tags = $this->plan($metadata, 'tags');
        self::assertSame('array', $tags->kind);
        self::assertSame(TagDto::class, $tags->collectionClass);

        $names = array_map(static fn (DenormalizerProperty $plan): string => $plan->name, $metadata['properties']);
        self::assertNotContains('internal', $names);

        $readonly = $factory->metadataFor(ReadonlyDto::class);
        $readonlyName = $this->plan($readonly, 'name');
        self::assertFalse($readonlyName->directAssign);
        $readonlyObject = $readonly['reflection']->newInstanceWithoutConstructor();
        self::assertInstanceOf(ReadonlyDto::class, $readonlyObject);
        ($readonlyName->setter)($readonlyObject, 'Ada');
        self::assertSame('Ada', $readonlyObject->name);

        $private = $factory->metadataFor(PrivateDto::class);
        $privateName = $this->plan($private, 'name');
        self::assertSame('full_name', $privateName->key);
        self::assertFalse($privateName->directAssign);
        $privateObject = $private['reflection']->newInstanceWithoutConstructor();
        self::assertInstanceOf(PrivateDto::class, $privateObject);
        ($privateName->setter)($privateObject, 'John');
        self::assertSame('John', $privateObject->getName());

        $xmlUser = $factory->metadataFor(XmlUserDto::class);
        $id = $this->plan($xmlUser, 'id');
        self::assertSame('@id', $id->xmlAttributeKey);
        $language = $this->plan($xmlUser, 'language');
        self::assertSame('@lang', $language->xmlAttributeKey);
        $xmlTags = $this->plan($xmlUser, 'tags');
        self::assertSame(['item' => 'tag', 'wrapper' => 'tags'], $xmlTags->xmlList);

        $xmlNote = $factory->metadataFor(XmlNoteDto::class);
        self::assertTrue($this->plan($xmlNote, 'text')->xmlValue);

        $child = $factory->metadataFor(InternalChildDto::class);
        $childNames = array_map(static fn (DenormalizerProperty $plan): string => $plan->name, $child['properties']);
        self::assertNotContains('ignored', $childNames);

        try {
            $factory->metadataFor('Renesans\\Serializer\\Tests\\Fixtures\\MissingDto', 'root.child');
            self::fail('Expected MappingException');
        } catch (MappingException $exception) {
            self::assertSame(
                'Class "Renesans\Serializer\Tests\Fixtures\MissingDto" does not exist at "root.child"',
                $exception->getMessage(),
            );
        }
    }

    public function testValueConverterConvertsScalarsAndRejectsInvalidValues(): void
    {
        $types = new DenormalizerTypeResolver();
        $factory = new DenormalizerMetadataFactory($types);
        $converter = new DenormalizerValueConverter($types, static function (): object {
            throw new RuntimeException('Unexpected nested hydration');
        });
        $metadata = $factory->metadataFor(InternalScalarsDto::class);

        $int = $this->plan($metadata, 'intValue');
        self::assertSame(42, $converter->convert(' 42 ', $int, 'intValue', false));
        self::assertSame(7, $converter->convert('+7', $int, 'intValue', false));
        self::assertSame(-12, $converter->convert('-12', $int, 'intValue', false));
        self::assertSame(0, $converter->convert('000', $int, 'intValue', false));
        self::assertSame(4, $converter->convert(4.0, $int, 'intValue', false));
        self::assertSame(9, $converter->convert(9, $int, 'intValue', false));
        foreach (['4.5', '007', 'abc', [], 4.5, INF] as $invalid) {
            try {
                $converter->convert($invalid, $int, 'intValue', false);
                self::fail('Expected MappingException for int value');
            } catch (MappingException $exception) {
                self::assertStringContainsString('intValue', $exception->getMessage());
            }
        }

        $float = $this->plan($metadata, 'floatValue');
        self::assertSame(1.5, $converter->convert(' 1.5 ', $float, 'floatValue', false));
        self::assertSame(2.0, $converter->convert(2, $float, 'floatValue', false));
        foreach (['abc', INF, []] as $invalid) {
            try {
                $converter->convert($invalid, $float, 'floatValue', false);
                self::fail('Expected MappingException for float value');
            } catch (MappingException) {
                self::addToAssertionCount(1);
            }
        }

        $string = $this->plan($metadata, 'stringValue');
        self::assertSame('123', $converter->convert(123, $string, 'stringValue', false));
        self::assertSame('1', $converter->convert(true, $string, 'stringValue', false));
        self::assertSame('cast', $converter->convert(new InternalStringable('cast'), $string, 'stringValue', false));
        try {
            $converter->convert([], $string, 'stringValue', false);
            self::fail('Expected MappingException');
        } catch (MappingException) {
            self::addToAssertionCount(1);
        }

        $bool = $this->plan($metadata, 'boolValue');
        self::assertTrue($converter->convert(' TRUE ', $bool, 'boolValue', false));
        self::assertTrue($converter->convert('1', $bool, 'boolValue', false));
        self::assertTrue($converter->convert(1, $bool, 'boolValue', false));
        self::assertFalse($converter->convert('false', $bool, 'boolValue', false));
        self::assertFalse($converter->convert(0, $bool, 'boolValue', false));
        try {
            $converter->convert('maybe', $bool, 'boolValue', false);
            self::fail('Expected MappingException');
        } catch (MappingException) {
            self::addToAssertionCount(1);
        }

        $mixed = $this->plan($metadata, 'mixedValue');
        $object = new \stdClass();
        self::assertSame($object, $converter->convert($object, $mixed, 'mixedValue', false));

        $literalMetadata = $factory->metadataFor(InternalLiteralDto::class);
        self::assertTrue($converter->convert('true', $this->plan($literalMetadata, 'yes'), 'yes', false));
        self::assertFalse($converter->convert('0', $this->plan($literalMetadata, 'no'), 'no', false));
        try {
            $converter->convert('false', $this->plan($literalMetadata, 'yes'), 'yes', false);
            self::fail('Expected MappingException');
        } catch (MappingException $exception) {
            self::assertStringContainsString('must be true', $exception->getMessage());
        }
    }

    public function testValueConverterHandlesEnumsAndDateTimes(): void
    {
        $types = new DenormalizerTypeResolver();
        $factory = new DenormalizerMetadataFactory($types);
        $converter = new DenormalizerValueConverter($types, static fn (): object => new \stdClass());

        $user = $factory->metadataFor(UserDto::class);
        $status = $this->plan($user, 'status');
        self::assertSame(StatusEnum::Active, $converter->convert('active', $status, 'status', false));
        self::assertSame(StatusEnum::Active, $converter->convert(StatusEnum::Active, $status, 'status', false));
        try {
            $converter->convert('deleted', $status, 'status', false);
            self::fail('Expected MappingException');
        } catch (MappingException $exception) {
            self::assertStringContainsString('not a valid backing value', $exception->getMessage());
            self::assertNotNull($exception->getPrevious());
        }

        $priority = $this->plan($user, 'priority');
        self::assertSame(PriorityEnum::High, $converter->convert('10', $priority, 'priority', false));
        self::assertSame(PriorityEnum::Low, $converter->convert(1, $priority, 'priority', false));

        $literalMetadata = $factory->metadataFor(InternalLiteralDto::class);
        $unit = $this->plan($literalMetadata, 'unit');
        self::assertSame(InternalUnitEnum::One, $converter->convert(InternalUnitEnum::One, $unit, 'unit', false));
        try {
            $converter->convert('One', $unit, 'unit', false);
            self::fail('Expected MappingException');
        } catch (MappingException $exception) {
            self::assertStringContainsString('must be an instance of enum', $exception->getMessage());
        }

        $dateTime = $factory->metadataFor(DateTimeDto::class);
        $date = $this->plan($dateTime, 'date');
        $convertedDate = $converter->convert('2024-05-06', $date, 'date', false);
        self::assertInstanceOf(DateTimeImmutable::class, $convertedDate);
        self::assertSame('2024-05-06', $convertedDate->format('Y-m-d'));

        $mutable = $this->plan($dateTime, 'mutableDate');
        $convertedMutable = $converter->convert('06/05/2024 14:30', $mutable, 'mutableDate', false);
        self::assertInstanceOf(DateTime::class, $convertedMutable);
        self::assertSame('2024-05-06 14:30', $convertedMutable->format('Y-m-d H:i'));
        self::assertInstanceOf(
            DateTime::class,
            $converter->convert(new DateTimeImmutable('2024-05-06T14:30:00+00:00'), $mutable, 'mutableDate', false),
        );

        $timestamp = $this->plan($dateTime, 'timestamp');
        $convertedTimestamp = $converter->convert('2024-05-06T14:30:00+00:00', $timestamp, 'timestamp', false);
        self::assertInstanceOf(DateTimeImmutable::class, $convertedTimestamp);
        self::assertSame('2024-05-06T14:30:00+00:00', $convertedTimestamp->format(DATE_ATOM));
        self::assertSame($convertedTimestamp, $converter->convert($convertedTimestamp, $timestamp, 'timestamp', false));
        self::assertInstanceOf(
            DateTimeImmutable::class,
            $converter->convert(new DateTime('2024-05-06T14:30:00+00:00'), $timestamp, 'timestamp', false),
        );

        $invalidCases = [
            ['2024-5-6', $date, 'date'],
            ['not-a-date', $timestamp, 'timestamp'],
            [123, $timestamp, 'timestamp'],
        ];
        foreach ($invalidCases as [$invalid, $plan, $path]) {
            try {
                $converter->convert($invalid, $plan, $path, false);
                self::fail('Expected MappingException for ' . (string) $invalid);
            } catch (MappingException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testValueConverterHandlesCollectionsUnionsAndObjects(): void
    {
        $types = new DenormalizerTypeResolver();
        $factory = new DenormalizerMetadataFactory($types);
        $calls = [];
        $converter = new DenormalizerValueConverter($types, function (array $data, string $class, bool $xml, string $path) use (&$calls): object {
            $calls[] = [$data, $class, $xml, $path];

            return match ($class) {
                OrderItemDto::class => new OrderItemDto(),
                AddressDto::class => new AddressDto(),
                default => new TagDto(),
            };
        });

        $order = $factory->metadataFor(OrderDto::class);
        $items = $this->plan($order, 'items');
        $convertedItems = $converter->convert([['price' => 5], ['price' => '7']], $items, 'items', false);
        self::assertIsArray($convertedItems);
        self::assertCount(2, $convertedItems);
        self::assertSame(
            [
                [['price' => 5], OrderItemDto::class, false, 'items[0]'],
                [['price' => '7'], OrderItemDto::class, false, 'items[1]'],
            ],
            $calls,
        );

        $calls = [];
        $enumCollection = $factory->metadataFor(EnumCollectionDto::class);
        $statuses = $this->plan($enumCollection, 'statuses');
        self::assertSame(
            [StatusEnum::Active, StatusEnum::Archived],
            $converter->convert(['active', 'archived'], $statuses, 'statuses', false),
        );
        self::assertSame([], $calls);

        try {
            $converter->convert(['active', null], $statuses, 'statuses', false);
            self::fail('Expected MappingException');
        } catch (MappingException $exception) {
            self::assertStringContainsString('statuses[1]', $exception->getMessage());
        }

        $user = $factory->metadataFor(UserDto::class);
        $addressPlan = $this->plan($user, 'address');
        $address = $converter->convert(['street' => 'Main', 'city' => 'Paris'], $addressPlan, 'address', false);
        self::assertInstanceOf(AddressDto::class, $address);
        self::assertSame([[['street' => 'Main', 'city' => 'Paris'], AddressDto::class, false, 'address']], $calls);

        $calls = [];
        $converter->convert('scalar text', $addressPlan, 'address', true);
        self::assertSame([[['#text' => 'scalar text'], AddressDto::class, true, 'address']], $calls);

        $calls = [];
        $existing = new AddressDto();
        self::assertSame($existing, $converter->convert($existing, $addressPlan, 'address', false));
        self::assertSame([], $calls);

        $intersection = $factory->metadataFor(InternalIntersectionDto::class);
        $bothPlan = $this->plan($intersection, 'value');
        $both = new InternalBoth();
        self::assertSame($both, $converter->convert($both, $bothPlan, 'value', false));
        try {
            $converter->convert(new InternalOnlyFirst(), $bothPlan, 'value', false);
            self::fail('Expected MappingException');
        } catch (MappingException $exception) {
            self::assertStringContainsString('must implement', $exception->getMessage());
        }

        $union = $factory->metadataFor(InternalUnionDto::class);
        $unionPlan = $this->plan($union, 'value');
        self::assertSame(StatusEnum::Active, $converter->convert('active', $unionPlan, 'value', false));
        self::assertSame(10, $converter->convert(10, $unionPlan, 'value', false));
        try {
            $converter->convert('nope', $unionPlan, 'value', false);
            self::fail('Expected MappingException');
        } catch (MappingException $exception) {
            self::assertStringContainsString('does not match any union type', $exception->getMessage());
        }

        $interface = $factory->metadataFor(InternalTypesDto::class);
        $interfacePlan = $this->plan($interface, 'interfaceValue');
        $only = new InternalOnlyFirst();
        self::assertSame($only, $converter->convert($only, $interfacePlan, 'interfaceValue', false));
        try {
            $converter->convert(new \stdClass(), $interfacePlan, 'interfaceValue', false);
            self::fail('Expected MappingException');
        } catch (MappingException $exception) {
            self::assertStringContainsString('must implement', $exception->getMessage());
        }

        $special = $factory->metadataFor(InternalSpecialDto::class);
        self::assertSame($only, $converter->convert($only, $this->plan($special, 'obj'), 'obj', false));
        self::assertSame([1, 2], $converter->convert([1, 2], $this->plan($special, 'iter'), 'iter', false));
        foreach (['obj' => 'no', 'iter' => 'no'] as $property => $invalid) {
            try {
                $converter->convert($invalid, $this->plan($special, $property), $property, false);
                self::fail('Expected MappingException');
            } catch (MappingException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testHydratorHandlesNullableXmlDefaultsAndPaths(): void
    {
        $types = new DenormalizerTypeResolver();
        $factory = new DenormalizerMetadataFactory($types);
        $hydrator = new DenormalizerHydrator($types, $factory);

        $user = $hydrator->hydrate(['id' => 1, 'user_name' => 'A', 'email_address' => null], UserDto::class, false, '');
        self::assertInstanceOf(UserDto::class, $user);
        self::assertNull($user->email);

        $private = $hydrator->hydrate(['id' => '5', 'full_name' => 'John', 'created_at' => null], PrivateDto::class, false, '');
        self::assertInstanceOf(PrivateDto::class, $private);
        self::assertSame(5, $private->getId());
        self::assertSame('John', $private->getName());
        self::assertNull($private->getCreatedAt());

        $order = $hydrator->hydrate([
            '@id' => '5',
            'item' => ['1', '2'],
            'links' => ['link' => ['x', 'y']],
            'priority' => '10',
        ], XmlOrderDto::class, true, '');
        self::assertInstanceOf(XmlOrderDto::class, $order);
        self::assertSame(5, $order->id);
        self::assertSame(['1', '2'], $order->items);
        self::assertSame(['x', 'y'], $order->links);
        self::assertSame(PriorityEnum::High, $order->priority);

        $item = $hydrator->hydrate(['price' => '12'], OrderItemDto::class, false, '');
        self::assertInstanceOf(OrderItemDto::class, $item);
        self::assertSame(12, $item->price);
        self::assertSame(1, $item->quantity);

        $nested = $hydrator->hydrate([
            'id' => 1,
            'user_name' => 'A',
            'address' => ['street' => 'Main', 'city' => 'Paris', 'ignored' => true],
        ], UserDto::class, false, '');
        self::assertInstanceOf(UserDto::class, $nested);
        self::assertInstanceOf(AddressDto::class, $nested->address);
        self::assertSame('Main', $nested->address->street);

        try {
            $hydrator->hydrate([
                'id' => 1,
                'user_name' => 'A',
                'address' => ['street' => ['wrong'], 'city' => 'Paris'],
            ], UserDto::class, false, '');
            self::fail('Expected MappingException');
        } catch (MappingException $exception) {
            self::assertStringContainsString('address.street', $exception->getMessage());
        }
    }

    public function testHydratorStrictModeRejectsUnknownFieldsWithNestedPath(): void
    {
        $types = new DenormalizerTypeResolver();
        $factory = new DenormalizerMetadataFactory($types);
        $hydrator = new DenormalizerHydrator($types, $factory, true);

        try {
            $hydrator->hydrate([
                'id' => 1,
                'user_name' => 'A',
                'address' => ['street' => 'Main', 'city' => 'Paris', 'extra' => true],
            ], UserDto::class, false, '');
            self::fail('Expected MappingException');
        } catch (MappingException $exception) {
            self::assertStringContainsString('Unknown field "extra"', $exception->getMessage());
            self::assertStringContainsString('at "address"', $exception->getMessage());
        }
    }

    /**
     * @param class-string $class
     */
    private function property(string $class, string $name): \ReflectionProperty
    {
        return new \ReflectionProperty($class, $name);
    }

    /**
     * @param array{reflection: \ReflectionClass<object>, properties: list<DenormalizerProperty>} $metadata
     */
    private function plan(array $metadata, string $name): DenormalizerProperty
    {
        foreach ($metadata['properties'] as $plan) {
            if ($plan->name === $name) {
                return $plan;
            }
        }

        throw new RuntimeException('Missing plan for property ' . $name);
    }
}

interface InternalFirst
{
}

interface InternalSecond
{
}

final class InternalOnlyFirst implements InternalFirst
{
}

final class InternalBoth implements InternalFirst, InternalSecond
{
}

final class InternalMutableDate extends DateTime
{
}

enum InternalUnitEnum
{
    case One;
}

final class InternalStringable implements Stringable
{
    public function __construct(private readonly string $value)
    {
    }

    public function __toString(): string
    {
        return $this->value;
    }
}

class InternalBaseDto
{
}

final class InternalChildDto extends InternalBaseDto
{
    public parent $parentValue;

    public static string $ignored = 'static';
}

final class InternalTypesDto
{
    public int $intValue;

    public ?string $nullable;

    public int|string $union;

    public InternalFirst&InternalSecond $intersection;

    public StatusEnum $enum;

    public DateTimeImmutable $date;

    public TagDto $dto;

    public InternalFirst $interfaceValue;

    public mixed $mixedValue;

    public self $selfValue;
}

final class InternalScalarsDto
{
    public int $intValue;

    public float $floatValue;

    public string $stringValue;

    public bool $boolValue;

    public mixed $mixedValue;
}

final class InternalLiteralDto
{
    public true $yes;

    public false $no;

    public InternalUnitEnum $unit;
}

final class InternalSpecialDto
{
    public object $obj;

    /** @var iterable<array-key, mixed> */
    public iterable $iter;
}

final class InternalIntersectionDto
{
    public InternalFirst&InternalSecond $value;
}

final class InternalUnionDto
{
    public StatusEnum|int $value;
}
