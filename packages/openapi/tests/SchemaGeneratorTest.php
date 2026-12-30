<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Renesans\OpenApi\SchemaGenerationException;
use Renesans\OpenApi\SchemaGenerator;
use Renesans\OpenApi\Tests\Fixtures\AddressDto;
use Renesans\OpenApi\Tests\Fixtures\ConstraintsDto;
use Renesans\OpenApi\Tests\Fixtures\ConstructorDocDto;
use Renesans\OpenApi\Tests\Fixtures\EnumBucketDto;
use Renesans\OpenApi\Tests\Fixtures\GenericDto;
use Renesans\OpenApi\Tests\Fixtures\PriorityEnum;
use Renesans\OpenApi\Tests\Fixtures\PrivatePromotedDto;
use Renesans\OpenApi\Tests\Fixtures\RecursiveNodeDto;
use Renesans\OpenApi\Tests\Fixtures\SchemaMetaDto;
use Renesans\OpenApi\Tests\Fixtures\SelfRefDto;
use Renesans\OpenApi\Tests\Fixtures\SerializationDto;
use Renesans\OpenApi\Tests\Fixtures\StatusEnum;
use Renesans\OpenApi\Tests\Fixtures\UnionDto;
use Renesans\OpenApi\Tests\Fixtures\UnitEnumDto;
use Renesans\OpenApi\Tests\Fixtures\UnitSuitEnum;

require_once __DIR__ . '/Fixtures/Fixtures.php';

final class SchemaGeneratorTest extends TestCase
{
    public function testScalarsNullableUnionAndEnums(): void
    {
        $generator = new SchemaGenerator();

        self::assertSame(['type' => 'string'], $generator->schemaForTypeName('string'));
        self::assertSame(['type' => 'integer'], $generator->schemaForTypeName('int'));
        self::assertSame(['type' => 'number'], $generator->schemaForTypeName('float'));
        self::assertSame(['type' => 'boolean'], $generator->schemaForTypeName('bool'));
        self::assertSame(['type' => 'null'], $generator->schemaForTypeName('null'));
        self::assertSame(['type' => 'array'], $generator->schemaForTypeName('array'));
        self::assertSame(['type' => 'object'], $generator->schemaForTypeName('object'));
        self::assertSame(['type' => 'integer', 'nullable' => true], $generator->schemaForTypeName('?int'));
        self::assertSame(['type' => 'string', 'nullable' => true], $generator->schemaForTypeName('string|null'));
        self::assertSame(
            ['oneOf' => [['type' => 'string'], ['type' => 'integer']]],
            $generator->schemaForTypeName('string|int'),
        );
        self::assertSame(
            ['type' => 'string', 'format' => 'date-time'],
            $generator->schemaForTypeName(DateTimeImmutable::class),
        );
        self::assertSame(
            ['type' => 'string', 'enum' => ['active', 'blocked']],
            $generator->schemaForTypeName(StatusEnum::class),
        );
        self::assertSame(
            ['type' => 'integer', 'enum' => [1, 2]],
            $generator->schemaForTypeName(PriorityEnum::class),
        );
        self::assertSame(
            ['type' => 'array', 'items' => ['type' => 'integer']],
            $generator->schemaForTypeName('list<int>'),
        );
        self::assertSame(
            ['type' => 'array', 'items' => ['type' => 'string']],
            $generator->schemaForTypeName('string[]'),
        );
        self::assertSame(
            ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
            $generator->schemaForTypeName('array<string, int>'),
        );
    }

    public function testNestedGenericAndNullableProperties(): void
    {
        $generator = new SchemaGenerator();
        $ref = $generator->schemaForClass(GenericDto::class);

        self::assertSame(['$ref' => '#/components/schemas/GenericDto'], $ref);

        $components = $generator->components();
        self::assertArrayHasKey('GenericDto', $components);
        self::assertArrayHasKey('AddressDto', $components);

        $properties = $components['GenericDto']['properties'];
        self::assertSame(
            ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/AddressDto'], 'default' => []],
            $properties['list'],
        );
        self::assertSame(
            ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/AddressDto'], 'default' => []],
            $properties['map'],
        );
        self::assertSame(
            ['type' => 'array', 'items' => ['type' => 'string'], 'default' => []],
            $properties['intMap'],
        );
        self::assertSame(
            ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/AddressDto'], 'default' => []],
            $properties['nestedList'],
        );
        self::assertSame(
            [
                'type' => 'object',
                'additionalProperties' => [
                    'type' => 'array',
                    'items' => ['type' => 'integer'],
                ],
                'default' => [],
            ],
            $properties['nestedGeneric'],
        );
        self::assertSame(
            [
                'type' => 'array',
                'items' => ['$ref' => '#/components/schemas/AddressDto'],
                'nullable' => true,
            ],
            $properties['optionalList'],
        );
        self::assertSame(
            [
                '$ref' => '#/components/schemas/AddressDto',
                'nullable' => true,
            ],
            $properties['single'],
        );

        $address = $components['AddressDto'];
        self::assertSame('Postal address', $address['description']);
        self::assertSame(['city'], $address['required']);
        self::assertSame(['type' => 'string'], $address['properties']['city']);
        self::assertSame(['type' => 'string', 'nullable' => true], $address['properties']['zip']);
    }

    public function testConstructorDocGenerics(): void
    {
        $generator = new SchemaGenerator();
        $generator->schemaForClass(ConstructorDocDto::class);
        $component = $generator->components()['ConstructorDocDto'];

        self::assertSame(
            ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/AddressDto']],
            $component['properties']['items'],
        );
        self::assertSame(['items'], $component['required']);
    }

    public function testSerializationAttributesAndApiProperty(): void
    {
        $generator = new SchemaGenerator();
        $generator->schemaForClass(SerializationDto::class);
        $component = $generator->components()['SerializationDto'];
        $properties = $component['properties'];

        self::assertArrayHasKey('user_name', $properties);
        self::assertArrayNotHasKey('name', $properties);
        self::assertArrayNotHasKey('secret', $properties);
        self::assertArrayNotHasKey('hidden', $properties);
        self::assertSame(['type' => 'string', 'format' => 'date'], $properties['birthday']);
        self::assertSame(['type' => 'string', 'example' => 'abc', 'default' => ''], $properties['example']);
        self::assertSame(['type' => 'string', 'default' => ''], $properties['plain']);

        $metaGenerator = new SchemaGenerator();
        $metaGenerator->schemaForClass(SchemaMetaDto::class);
        self::assertArrayHasKey('CustomSchema', $metaGenerator->components());
        $meta = $metaGenerator->components()['CustomSchema'];

        self::assertSame('Custom', $meta['title']);
        self::assertSame('Custom desc', $meta['description']);
        self::assertSame(['value' => 'x'], $meta['example']);
        self::assertTrue($meta['deprecated']);
        self::assertFalse($meta['additionalProperties']);
        self::assertArrayNotHasKey('required', $meta);

        $renamed = $meta['properties']['renamed'];
        self::assertSame('string', $renamed['type']);
        self::assertSame('custom', $renamed['format']);
        self::assertSame('desc', $renamed['description']);
        self::assertSame('ex', $renamed['example']);
        self::assertSame('d', $renamed['default']);
        self::assertSame(['d', 'x'], $renamed['enum']);
        self::assertTrue($renamed['nullable']);
        self::assertTrue($renamed['readOnly']);
        self::assertFalse($renamed['writeOnly']);
        self::assertTrue($renamed['deprecated']);
        self::assertArrayNotHasKey('value', $meta['properties']);
    }

    public function testOnlyPublicPromotedPropertiesAreIncluded(): void
    {
        $generator = new SchemaGenerator();
        $generator->schemaForClass(PrivatePromotedDto::class);
        $properties = $generator->components()['PrivatePromotedDto']['properties'] ?? [];

        self::assertArrayHasKey('visible', $properties);
        self::assertArrayNotHasKey('hidden', $properties);
        self::assertArrayNotHasKey('protectedValue', $properties);
    }

    public function testValidationConstraintsMapping(): void
    {
        $generator = new SchemaGenerator();
        $generator->schemaForClass(ConstraintsDto::class);
        $component = $generator->components()['ConstraintsDto'];
        $properties = $component['properties'];

        self::assertContains('required', $component['required']);
        self::assertContains('notBlank', $component['required']);
        self::assertSame(1, $properties['notBlank']['minLength']);
        self::assertSame(2, $properties['length']['minLength']);
        self::assertSame(10, $properties['length']['maxLength']);
        self::assertSame(1, $properties['range']['minimum']);
        self::assertSame(5, $properties['range']['maximum']);
        self::assertSame('email', $properties['email']['format']);
        self::assertSame('uri', $properties['url']['format']);
        self::assertSame('string', $properties['url']['type']);
        self::assertSame('^[a-z]+$', $properties['regex']['pattern']);
        self::assertSame(['a', 'b'], $properties['choice']['enum']);
        self::assertSame('integer', $properties['integer']['type']);
        self::assertSame('number', $properties['numeric']['type']);
        self::assertSame(0, $properties['positive']['exclusiveMinimum']);
        self::assertSame(0, $properties['positiveZero']['minimum']);
        self::assertSame('boolean', $properties['boolean']['type']);
        self::assertSame('date-time', $properties['dateTime']['format']);
        self::assertSame('uuid', $properties['uuid']['format']);
        self::assertSame('array', $properties['count']['type']);
        self::assertSame(1, $properties['count']['minItems']);
        self::assertSame(3, $properties['count']['maxItems']);
        self::assertSame('array', $properties['each']['type']);
        self::assertSame('email', $properties['each']['items']['format']);
        self::assertSame('string', $properties['each']['items']['type']);
        self::assertSame('$ref', array_key_first($properties['valid']));
        self::assertSame('#/components/schemas/AddressDto', $properties['valid']['$ref']);
        self::assertSame(['type' => 'string', 'default' => 'g'], $properties['grouped']);
    }

    public function testRecursiveAndSelfReferences(): void
    {
        $generator = new SchemaGenerator();
        $generator->schemaForClass(RecursiveNodeDto::class);
        $generator->schemaForClass(SelfRefDto::class);

        $node = $generator->components()['RecursiveNodeDto'];
        self::assertSame(
            [
                '$ref' => '#/components/schemas/RecursiveNodeDto',
                'nullable' => true,
            ],
            $node['properties']['next'],
        );

        $self = $generator->components()['SelfRefDto'];
        self::assertSame(
            [
                '$ref' => '#/components/schemas/SelfRefDto',
                'nullable' => true,
            ],
            $self['properties']['parent'],
        );
    }

    public function testDtoUnionAndEnumProperties(): void
    {
        $generator = new SchemaGenerator();
        $generator->schemaForClass(UnionDto::class);
        $union = $generator->components()['UnionDto'];

        self::assertSame(
            ['oneOf' => [['type' => 'string'], ['type' => 'integer']]],
            $union['properties']['id'],
        );
        self::assertSame(
            ['$ref' => '#/components/schemas/AddressDto', 'nullable' => true],
            $union['properties']['address'],
        );
        self::assertSame(
            [
                'oneOf' => [
                    ['$ref' => '#/components/schemas/AddressDto'],
                    ['type' => 'string'],
                ],
            ],
            $union['properties']['mixedValue'],
        );

        $generator->schemaForClass(EnumBucketDto::class);
        $bucket = $generator->components()['EnumBucketDto'];
        self::assertSame(
            ['type' => 'string', 'enum' => ['active', 'blocked'], 'default' => 'active'],
            $bucket['properties']['status'],
        );
        self::assertSame(
            ['type' => 'integer', 'enum' => [1, 2], 'default' => 1],
            $bucket['properties']['priority'],
        );
    }

    public function testNonStrictFallbackAndDiagnostics(): void
    {
        $generator = new SchemaGenerator();

        self::assertSame([], $generator->schemaForTypeName('MissingClass'));
        self::assertSame([], $generator->schemaForClass('MissingClass'));
        self::assertNotEmpty($generator->diagnostics());

        $enumGenerator = new SchemaGenerator();
        $enumGenerator->schemaForClass(UnitEnumDto::class);
        $component = $enumGenerator->components()['UnitEnumDto'];

        self::assertSame([], $component['properties']['suit']);
        self::assertNotEmpty($enumGenerator->diagnostics());
        self::assertSame(UnitSuitEnum::class, $enumGenerator->diagnostics()[0]->subject);
    }

    public function testStrictModeThrows(): void
    {
        $generator = new SchemaGenerator(strict: true);

        $this->expectException(SchemaGenerationException::class);
        $generator->schemaForTypeName('MissingClass');
    }

    public function testStrictModeThrowsForUnitEnum(): void
    {
        $generator = new SchemaGenerator(strict: true);

        $this->expectException(SchemaGenerationException::class);
        $generator->schemaForTypeName(UnitSuitEnum::class);
    }

    public function testStrictModeCanBeToggled(): void
    {
        $generator = new SchemaGenerator();
        self::assertFalse($generator->isStrict());
        $generator->setStrict(true);
        self::assertTrue($generator->isStrict());
        self::assertInstanceOf(SchemaGenerator::class, $generator);
    }
}
