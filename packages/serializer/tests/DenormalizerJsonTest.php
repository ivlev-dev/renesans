<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Renesans\Serializer\Denormalizer;
use Renesans\Serializer\Exception\MalformedPayloadException;
use Renesans\Serializer\Exception\MappingException;
use Renesans\Serializer\Tests\Fixtures\AddressDto;
use Renesans\Serializer\Tests\Fixtures\DateTimeDto;
use Renesans\Serializer\Tests\Fixtures\EnumCollectionDto;
use Renesans\Serializer\Tests\Fixtures\ExtendedUserDto;
use Renesans\Serializer\Tests\Fixtures\OrderDto;
use Renesans\Serializer\Tests\Fixtures\PriorityEnum;
use Renesans\Serializer\Tests\Fixtures\PrivateDto;
use Renesans\Serializer\Tests\Fixtures\ReadonlyDto;
use Renesans\Serializer\Tests\Fixtures\StatusEnum;
use Renesans\Serializer\Tests\Fixtures\TagDto;
use Renesans\Serializer\Tests\Fixtures\UserDto;

final class DenormalizerJsonTest extends TestCase
{
    #[Test]
    public function mapsCompleteJsonToTypedDto(): void
    {
        $denormalizer = new Denormalizer();
        $user = $denormalizer->denormalizeJson(json_encode([
            'id' => 7,
            'user_name' => 'Alice',
            'email_address' => 'alice@example.com',
            'active' => false,
            'tags' => [
                ['name' => 'vip', 'weight' => 3],
                ['name' => 'new'],
            ],
            'address' => ['street' => 'Main', 'city' => 'Paris'],
            'status' => 'active',
            'priority' => 10,
            'internal' => 'hacked',
            'unknown' => 'ignored',
        ], JSON_THROW_ON_ERROR), UserDto::class);

        self::assertInstanceOf(UserDto::class, $user);
        self::assertSame(7, $user->id);
        self::assertSame('Alice', $user->name);
        self::assertSame('alice@example.com', $user->email);
        self::assertFalse($user->active);
        self::assertCount(2, $user->tags);
        self::assertInstanceOf(TagDto::class, $user->tags[0]);
        self::assertSame('vip', $user->tags[0]->name);
        self::assertSame(3, $user->tags[0]->weight);
        self::assertSame('new', $user->tags[1]->name);
        self::assertNull($user->tags[1]->weight);
        self::assertInstanceOf(AddressDto::class, $user->address);
        self::assertSame('Main', $user->address->street);
        self::assertSame('Paris', $user->address->city);
        self::assertNull($user->address->postalCode);
        self::assertSame(StatusEnum::Active, $user->status);
        self::assertSame(PriorityEnum::High, $user->priority);
        self::assertSame('secret', $user->internal);
    }

    #[Test]
    public function appliesDefaultsAndNullableValuesWhenFieldsMissing(): void
    {
        $denormalizer = new Denormalizer();
        $user = $denormalizer->denormalize([
            'id' => 1,
            'user_name' => 'Bob',
            'email_address' => null,
            'address' => null,
            'tags' => [],
        ], UserDto::class);

        self::assertInstanceOf(UserDto::class, $user);
        self::assertSame(1, $user->id);
        self::assertSame('Bob', $user->name);
        self::assertNull($user->email);
        self::assertTrue($user->active);
        self::assertSame([], $user->tags);
        self::assertNull($user->address);
        self::assertNull($user->status);
        self::assertNull($user->priority);
    }

    #[Test]
    public function coercesScalarValues(): void
    {
        $denormalizer = new Denormalizer();
        $user = $denormalizer->denormalize([
            'id' => '42',
            'user_name' => 123,
            'email_address' => false,
            'active' => 'false',
        ], UserDto::class);

        self::assertInstanceOf(UserDto::class, $user);
        self::assertSame(42, $user->id);
        self::assertSame('123', $user->name);
        self::assertSame('', $user->email);
        self::assertFalse($user->active);
    }

    #[Test]
    public function leavesMissingRequiredPropertyUninitialized(): void
    {
        $denormalizer = new Denormalizer();
        $user = $denormalizer->denormalize(['user_name' => 'NoId'], UserDto::class);

        self::assertInstanceOf(UserDto::class, $user);
        self::assertSame('NoId', $user->name);
        self::assertFalse((new ReflectionProperty(UserDto::class, 'id'))->isInitialized($user));
        self::assertTrue((new ReflectionProperty(UserDto::class, 'status'))->isInitialized($user));
        self::assertNull($user->status);
    }

    #[Test]
    public function populatesReadonlyPropertiesWithoutConstructor(): void
    {
        $denormalizer = new Denormalizer();
        $dto = $denormalizer->denormalize(['name' => 'Ada', 'age' => '30'], ReadonlyDto::class);

        self::assertInstanceOf(ReadonlyDto::class, $dto);
        self::assertSame('Ada', $dto->name);
        self::assertSame(30, $dto->age);
    }

    #[Test]
    public function populatesPrivateAndInheritedProperties(): void
    {
        $denormalizer = new Denormalizer();
        $dto = $denormalizer->denormalize([
            'id' => '5',
            'full_name' => 'John',
            'created_at' => '2024-01-02T03:04:05+00:00',
            'baseCode' => 'ABC',
        ], PrivateDto::class);

        self::assertInstanceOf(PrivateDto::class, $dto);
        self::assertSame(5, $dto->getId());
        self::assertSame('John', $dto->getName());
        self::assertSame('ABC', $dto->getBaseCode());
        $createdAt = $dto->getCreatedAt();
        self::assertInstanceOf(DateTimeImmutable::class, $createdAt);
        self::assertSame('2024-01-02T03:04:05+00:00', $createdAt->format(DATE_ATOM));
    }

    #[Test]
    public function populatesInheritedProperties(): void
    {
        $denormalizer = new Denormalizer();
        $dto = $denormalizer->denormalize([
            'id' => 2,
            'user_name' => 'Sub',
            'role' => 'admin',
        ], ExtendedUserDto::class);

        self::assertInstanceOf(ExtendedUserDto::class, $dto);
        self::assertSame(2, $dto->id);
        self::assertSame('Sub', $dto->name);
        self::assertSame('admin', $dto->role);
    }

    #[Test]
    public function mapsEnumCollections(): void
    {
        $denormalizer = new Denormalizer();
        $dto = $denormalizer->denormalize([
            'statuses' => ['active', 'archived'],
            'priorities' => [1, '10'],
        ], EnumCollectionDto::class);

        self::assertInstanceOf(EnumCollectionDto::class, $dto);
        self::assertSame([StatusEnum::Active, StatusEnum::Archived], $dto->statuses);
        self::assertSame([PriorityEnum::Low, PriorityEnum::High], $dto->priorities);
    }

    #[Test]
    public function rejectsInvalidEnumCollectionItemWithPath(): void
    {
        $denormalizer = new Denormalizer();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('statuses[1]');

        $denormalizer->denormalize([
            'statuses' => ['active', 'unknown'],
            'priorities' => [],
        ], EnumCollectionDto::class);
    }

    #[Test]
    public function mapsDateTimesWithAndWithoutFormat(): void
    {
        $denormalizer = new Denormalizer();
        $dto = $denormalizer->denormalize([
            'date' => '2024-05-06',
            'mutableDate' => '06/05/2024 14:30',
            'timestamp' => '2024-05-06T14:30:00+00:00',
            'optional' => null,
        ], DateTimeDto::class);

        self::assertInstanceOf(DateTimeDto::class, $dto);
        self::assertSame('2024-05-06', $dto->date->format('Y-m-d'));
        self::assertSame('2024-05-06 14:30', $dto->mutableDate->format('Y-m-d H:i'));
        self::assertSame('2024-05-06T14:30:00+00:00', $dto->timestamp->format(DATE_ATOM));
        self::assertNull($dto->optional);
    }

    #[Test]
    public function convertsExistingDateTimeInterfaceValues(): void
    {
        $denormalizer = new Denormalizer();
        $source = new DateTimeImmutable('2024-01-01T00:00:00+00:00');
        $dto = $denormalizer->denormalize([
            'date' => new DateTimeImmutable('2024-02-03T00:00:00+00:00'),
            'mutableDate' => $source,
            'timestamp' => new \DateTime('2024-02-03T04:05:06+00:00'),
        ], DateTimeDto::class);

        self::assertInstanceOf(DateTimeDto::class, $dto);
        self::assertSame('2024-02-03', $dto->date->format('Y-m-d'));
        self::assertSame('2024-01-01', $dto->mutableDate->format('Y-m-d'));
        self::assertSame('2024-02-03T04:05:06+00:00', $dto->timestamp->format(DATE_ATOM));
    }

    #[Test]
    public function rejectsDateTimeNotMatchingStrictFormat(): void
    {
        $denormalizer = new Denormalizer();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('date');

        $denormalizer->denormalize([
            'date' => '2024-5-6',
            'mutableDate' => '06/05/2024 14:30',
            'timestamp' => '2024-05-06T14:30:00+00:00',
        ], DateTimeDto::class);
    }

    #[Test]
    public function rejectsInvalidDateTimeString(): void
    {
        $denormalizer = new Denormalizer();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('timestamp');

        $denormalizer->denormalize([
            'date' => '2024-05-06',
            'mutableDate' => '06/05/2024 14:30',
            'timestamp' => 'not-a-date',
        ], DateTimeDto::class);
    }

    #[Test]
    public function reportsNestedPropertyPathOnTypeMismatch(): void
    {
        $denormalizer = new Denormalizer();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('address.street');

        $denormalizer->denormalize([
            'id' => 1,
            'user_name' => 'A',
            'address' => ['street' => ['wrong'], 'city' => 'Paris'],
        ], UserDto::class);
    }

    #[Test]
    public function reportsCollectionItemPathOnTypeMismatch(): void
    {
        $denormalizer = new Denormalizer();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('items[0].price');

        $denormalizer->denormalize([
            'number' => 'N-1',
            'items' => [
                ['price' => 'not-a-number'],
            ],
        ], OrderDto::class);
    }

    #[Test]
    public function rejectsInvalidScalarTypes(): void
    {
        $denormalizer = new Denormalizer();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('id');

        $denormalizer->denormalize([
            'id' => 'abc',
            'user_name' => 'A',
        ], UserDto::class);
    }

    #[Test]
    public function coercesIntegerStringEdgeCasesConsistently(): void
    {
        $denormalizer = new Denormalizer();

        foreach (['42' => 42, '+7' => 7, '-0' => 0, '000' => 0, ' -12 ' => -12] as $raw => $expected) {
            $dto = $denormalizer->denormalize(['id' => $raw, 'user_name' => 'A'], UserDto::class);
            self::assertInstanceOf(UserDto::class, $dto);
            self::assertSame($expected, $dto->id);
        }

        foreach (['007', '999999999999999999999999', '4.5', 'abc'] as $raw) {
            try {
                $denormalizer->denormalize(['id' => $raw, 'user_name' => 'A'], UserDto::class);
                self::fail('Expected MappingException for ' . $raw);
            } catch (MappingException $exception) {
                self::assertStringContainsString('id', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function rejectsArrayForScalarProperty(): void
    {
        $denormalizer = new Denormalizer();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('id');

        $denormalizer->denormalize([
            'id' => [1],
            'user_name' => 'A',
        ], UserDto::class);
    }

    #[Test]
    public function rejectsNonArrayForNestedClass(): void
    {
        $denormalizer = new Denormalizer();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('address');

        $denormalizer->denormalize([
            'id' => 1,
            'user_name' => 'A',
            'address' => 'Main street',
        ], UserDto::class);
    }

    #[Test]
    public function rejectsInvalidEnumValue(): void
    {
        $denormalizer = new Denormalizer();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('status');

        $denormalizer->denormalize([
            'id' => 1,
            'user_name' => 'A',
            'status' => 'deleted',
        ], UserDto::class);
    }

    #[Test]
    public function strictModeRejectsUnknownFields(): void
    {
        $denormalizer = new Denormalizer(true);

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('unknown');

        $denormalizer->denormalize([
            'id' => 1,
            'user_name' => 'A',
            'unknown' => true,
        ], UserDto::class);
    }

    #[Test]
    public function rejectsMalformedJsonPayload(): void
    {
        $denormalizer = new Denormalizer();

        $this->expectException(MalformedPayloadException::class);

        $denormalizer->denormalizeJson('{broken', UserDto::class);
    }

    #[Test]
    public function rejectsJsonScalarPayload(): void
    {
        $denormalizer = new Denormalizer();

        $this->expectException(MalformedPayloadException::class);

        $denormalizer->denormalizeJson('"string"', UserDto::class);
    }
}
