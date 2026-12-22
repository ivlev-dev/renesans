<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Tests;

use DateTimeInterface;
use PHPUnit\Framework\TestCase;
use Renesans\OpenApi\Attribute\ApiSchema;
use Renesans\OpenApi\Internal\SchemaArrayUtil;
use Renesans\OpenApi\Internal\SchemaAttributeReader;
use Renesans\OpenApi\Internal\SchemaConstraintsApplier;
use Renesans\OpenApi\Internal\SchemaDocTypeParser;
use Renesans\OpenApi\Internal\SchemaDocTypeResolver;
use Renesans\OpenApi\Internal\SchemaIssueReporter;
use Renesans\OpenApi\Internal\SchemaNameResolver;
use Renesans\OpenApi\SchemaGenerationException;
use Renesans\OpenApi\SchemaGenerator;
use Renesans\OpenApi\Tests\Fixtures\AddressDto;
use Renesans\OpenApi\Tests\Fixtures\ConstructorDocDto;
use Renesans\OpenApi\Tests\Fixtures\ConstraintsDto;
use Renesans\OpenApi\Tests\Fixtures\GenericDto;
use Renesans\OpenApi\Tests\Fixtures\SchemaMetaDto;
use Renesans\OpenApi\Tests\Fixtures\StatusEnum;
use Renesans\Reflection\AttributeMetadata;
use Renesans\Reflection\ReflectionCache;
use Renesans\Reflection\TypeMetadata;
use Renesans\Validation\Attribute\Boolean;
use Renesans\Validation\Attribute\Choice;
use Renesans\Validation\Attribute\Count;
use Renesans\Validation\Attribute\DateTime as DateTimeConstraint;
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
use Renesans\Validation\Attribute\Valid;
use stdClass;

require_once __DIR__ . '/Fixtures/Fixtures.php';

final class SchemaGeneratorInternalTest extends TestCase
{
    public function testDocTypeParserExtractsPropertyAndParamDocs(): void
    {
        $parser = new SchemaDocTypeParser();
        $reflection = new ReflectionCache();

        $generic = $reflection->class(GenericDto::class)->getProperty('list');
        self::assertNotNull($generic);
        self::assertSame('list<AddressDto>', $parser->propertyDocType($generic));

        $map = $reflection->class(GenericDto::class)->getProperty('map');
        self::assertNotNull($map);
        self::assertSame('array<string, AddressDto>', $parser->propertyDocType($map));

        $constructor = $reflection->class(ConstructorDocDto::class)->getProperty('items');
        self::assertNotNull($constructor);
        self::assertSame('list<AddressDto>', $parser->propertyDocType($constructor));

        self::assertSame(['array<string, list<int>>', 'null'], $parser->splitTopLevel('array<string, list<int>>|null', '|'));
        self::assertSame(['int', ' list<string,int>'], $parser->splitTopLevel('int, list<string,int>', ','));
        self::assertSame(5, $parser->findTopLevelChar('array<int>', '<'));
        self::assertNull($parser->findTopLevelChar('int', '<'));
        self::assertTrue($parser->isBalancedOuter('(string|int)'));
        self::assertFalse($parser->isBalancedOuter('(a)|(b)'));

        self::assertSame('list<int>|null', $parser->extractDocType('/** @var list<int>|null desc */', '@var'));
        self::assertSame('int|string', $parser->extractParamDocType('/** @param int|string $value description */', 'value'));
        self::assertNull($parser->extractParamDocType('/** @param int $other */', 'value'));

        self::assertSame('Foo', $parser->readTypeToken('Foo $bar'));
        self::assertSame('Foo|Bar', $parser->readTypeToken('Foo | Bar'));
        self::assertNull($parser->readTypeToken('$bar'));
        self::assertNull($parser->readTypeToken(''));
    }

    public function testConstraintsApplierMapsAllSupportedConstraints(): void
    {
        $applier = new SchemaConstraintsApplier();

        self::assertSame([], $applier->apply([], [new Required(), new Valid()]));
        self::assertSame(['minLength' => 1], $applier->apply([], [new NotBlank()]));
        self::assertSame(['minLength' => 2], $applier->apply(['minLength' => 2], [new NotBlank()]));
        self::assertSame(
            ['minLength' => 2, 'maxLength' => 10],
            $applier->apply([], [new Length(min: 2, max: 10)]),
        );
        self::assertSame(
            ['minimum' => 1, 'maximum' => 5],
            $applier->apply([], [new Range(min: 1, max: 5)]),
        );

        self::assertSame(['format' => 'email', 'type' => 'string'], $applier->apply([], [new Email()]));
        self::assertSame(['type' => 'string', 'format' => 'uri'], $applier->apply(['type' => 'string'], [new Url()]));
        self::assertSame(['$ref' => '#/x', 'format' => 'email'], $applier->apply(['$ref' => '#/x'], [new Email()]));

        self::assertSame(['pattern' => '^[a-z]+$', 'type' => 'string'], $applier->apply([], [new Regex('~^[a-z]+$~i')]));
        self::assertSame('abc', $applier->apply([], [new Regex('#abc#')])['pattern']);
        self::assertSame(['type' => 'string', 'enum' => ['a', 'b']], $applier->apply(['type' => 'string'], [new Choice(['a', 'b'])]));

        self::assertSame(['type' => 'integer'], $applier->apply([], [new Integer()]));
        self::assertSame(['type' => 'number'], $applier->apply([], [new Numeric()]));
        self::assertSame(['exclusiveMinimum' => 0], $applier->apply([], [new Positive()]));
        self::assertSame(['minimum' => 0], $applier->apply([], [new Positive(allowZero: true)]));
        self::assertSame(['type' => 'boolean'], $applier->apply([], [new Boolean()]));
        self::assertSame(['type' => 'string', 'format' => 'date-time'], $applier->apply([], [new DateTimeConstraint()]));
        self::assertSame(['type' => 'string', 'format' => 'uuid'], $applier->apply([], [new Uuid()]));

        self::assertSame(
            ['type' => 'array', 'minItems' => 1, 'maxItems' => 3],
            $applier->apply([], [new Count(min: 1, max: 3)]),
        );
        self::assertSame(['type' => 'array'], $applier->apply([], [new Count()]));

        $each = $applier->apply(
            ['type' => 'array', 'items' => ['type' => 'string']],
            [new Each([new Length(min: 2), new Email()])],
        );
        self::assertSame('array', $each['type']);
        self::assertSame(['type' => 'string', 'minLength' => 2, 'format' => 'email'], $each['items']);

        self::assertSame(
            ['type' => 'string', 'format' => 'date'],
            $applier->applyDateTimeFormat(['type' => 'string', 'format' => 'date-time'], 'Y-m-d'),
        );
        self::assertSame(
            ['type' => 'string', 'format' => 'time'],
            $applier->applyDateTimeFormat(['type' => 'string', 'format' => 'date-time'], 'H:i:s'),
        );
        self::assertSame(
            ['type' => 'string', 'format' => 'date-time', 'x-php-format' => 'd.m.Y'],
            $applier->applyDateTimeFormat(['type' => 'string', 'format' => 'date-time'], 'd.m.Y'),
        );
        self::assertSame(
            ['type' => 'string'],
            $applier->applyDateTimeFormat(['type' => 'string'], 'Y-m-d'),
        );

        self::assertSame(['type' => 'null'], $applier->applyNullable(['type' => 'null']));
        self::assertSame(['nullable' => true], $applier->applyNullable([]));
        self::assertSame(['type' => 'string', 'nullable' => true], $applier->applyNullable(['type' => 'string']));
    }

    public function testIssueReporterTracksDiagnosticsAndStrictMode(): void
    {
        $reporter = new SchemaIssueReporter();
        self::assertFalse($reporter->isStrict());
        self::assertSame([], $reporter->unsupported('Foo', 'Bad type'));
        self::assertSame(1, $reporter->count());
        self::assertSame('Foo', $reporter->diagnostics()[0]->subject);
        self::assertSame('Bad type', $reporter->diagnostics()[0]->message);

        $reporter->setStrict(true);
        self::assertTrue($reporter->isStrict());
        try {
            $reporter->unsupported('Bar', 'Broken');
            self::fail('Expected SchemaGenerationException');
        } catch (SchemaGenerationException $exception) {
            self::assertSame('Broken: Bar', $exception->getMessage());
        }
    }

    public function testArrayUtilDetectsNestedReferences(): void
    {
        self::assertTrue(SchemaArrayUtil::containsRef(['oneOf' => [['type' => 'string'], ['$ref' => '#/x']]]));
        self::assertTrue(SchemaArrayUtil::containsRef(['$ref' => '#/x']));
        self::assertFalse(SchemaArrayUtil::containsRef(['type' => 'object', 'properties' => ['a' => ['type' => 'string']]]));
        self::assertFalse(SchemaArrayUtil::containsRef([]));
    }

    public function testNameResolverHandlesBuiltinsRelativeTypesAndDiagnostics(): void
    {
        $issues = new SchemaIssueReporter();
        $requested = [];
        $resolver = new SchemaNameResolver($issues);
        $resolver->setSchemaForClass(static function (string $class) use (&$requested): array {
            $requested[] = $class;

            return ['$ref' => '#/components/schemas/' . $class];
        });

        self::assertSame(['type' => 'integer'], $resolver->resolveName('int', null));
        self::assertSame(['type' => 'number'], $resolver->resolveName('float', null));
        self::assertSame(['type' => 'boolean'], $resolver->resolveName('bool', null));
        self::assertSame(['type' => 'array'], $resolver->resolveName('array', null));
        self::assertSame([], $resolver->resolveName('mixed', null));
        self::assertSame(['type' => 'object'], $resolver->resolveName(stdClass::class, null));
        self::assertSame(
            ['type' => 'string', 'format' => 'date-time'],
            $resolver->resolveName(DateTimeInterface::class, null),
        );
        self::assertSame(
            ['$ref' => '#/components/schemas/' . AddressDto::class],
            $resolver->resolveName(AddressDto::class, null),
        );
        self::assertSame(
            ['$ref' => '#/components/schemas/' . StatusEnum::class],
            $resolver->resolveName(StatusEnum::class, null),
        );
        self::assertSame(
            ['$ref' => '#/components/schemas/' . InternalParentDto::class],
            $resolver->resolveName('InternalParentDto', InternalChildDto::class),
        );
        self::assertSame(
            ['$ref' => '#/components/schemas/' . InternalChildDto::class],
            $resolver->resolveName('self', InternalChildDto::class),
        );
        self::assertSame(
            ['$ref' => '#/components/schemas/' . InternalParentDto::class],
            $resolver->resolveName('parent', InternalChildDto::class),
        );
        self::assertSame(
            ['$ref' => '#/components/schemas/' . InternalChildDto::class],
            $resolver->resolveName('static', InternalChildDto::class),
        );

        self::assertSame([], $resolver->resolveName('MissingType', null));
        self::assertSame('MissingType', $issues->diagnostics()[0]->subject);
        self::assertSame('Unknown or unsupported type', $issues->diagnostics()[0]->message);

        self::assertSame([], $resolver->resolveName('parent', null));
        self::assertSame('Parent type without class context', $issues->diagnostics()[1]->message);
        self::assertSame([], $resolver->resolveName('self', null));
        self::assertSame('Self type without class context', $issues->diagnostics()[2]->message);
        self::assertSame([], $resolver->resolveName('', null));
        self::assertSame('Type name must not be empty', $issues->diagnostics()[3]->message);
    }

    public function testNameResolverRequiresConfiguredClassResolver(): void
    {
        $resolver = new SchemaNameResolver(new SchemaIssueReporter());
        $this->expectException(\LogicException::class);
        $resolver->resolveName(AddressDto::class, null);
    }

    public function testDocTypeResolverHandlesUnionsGenericsAndNullable(): void
    {
        $parser = new SchemaDocTypeParser();
        $issues = new SchemaIssueReporter();
        $applier = new SchemaConstraintsApplier();
        $base = new SchemaNameResolver($issues);
        $base->setSchemaForClass(static fn (string $class): array => ['$ref' => '#/components/schemas/' . $class]);
        $resolver = new SchemaDocTypeResolver(
            $parser,
            $issues,
            $applier,
            static fn (string $name, ?string $contextClass): array => $base->resolveName($name, $contextClass),
        );

        $address = AddressDto::class;

        self::assertSame(['type' => 'string', 'nullable' => true], $resolver->resolveDocExpression('string|null', null));
        self::assertSame(['type' => 'integer', 'nullable' => true], $resolver->resolveDocExpression('?int', null));
        self::assertSame(
            ['oneOf' => [['type' => 'string'], ['type' => 'integer']]],
            $resolver->resolveDocExpression('string|int', null),
        );
        self::assertSame(
            ['oneOf' => [['type' => 'string'], ['type' => 'integer']]],
            $resolver->resolveDocExpression('(string|int)', null),
        );
        self::assertSame(
            ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/' . $address]],
            $resolver->resolveDocExpression('list<' . $address . '>', null),
        );
        self::assertSame(
            ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/' . $address]],
            $resolver->resolveDocExpression($address . '[]', null),
        );
        self::assertSame(
            ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
            $resolver->resolveDocExpression('array<string, int>', null),
        );
        self::assertSame(
            ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/' . $address]],
            $resolver->resolveDocExpression('array<int, ' . $address . '>', null),
        );
        self::assertSame(
            [
                'type' => 'object',
                'additionalProperties' => [
                    'type' => 'array',
                    'items' => ['type' => 'integer'],
                ],
            ],
            $resolver->resolveDocExpression('array<string, list<int>>', null),
        );
        self::assertSame(
            ['type' => 'array', 'items' => ['type' => 'integer']],
            $resolver->resolveDocExpression('Collection<int>', null),
        );
        self::assertSame(['type' => 'array'], $resolver->resolveDocExpression('array', null));

        $cached = $resolver->resolveDocExpression('list<' . $address . '>', null);
        self::assertSame($cached, $resolver->resolveDocExpression('list<' . $address . '>', null));

        self::assertSame([], $resolver->resolveDocExpression('?', null));
        self::assertSame('Empty type expression', $issues->diagnostics()[0]->message);
    }

    public function testAttributeReaderAndGeneratorFacadeAccessors(): void
    {
        $reflection = new ReflectionCache();
        $metadata = $reflection->class(SchemaMetaDto::class);
        $schemaAttribute = SchemaAttributeReader::findAttributeInstance($metadata->attributes, ApiSchema::class);
        self::assertInstanceOf(ApiSchema::class, $schemaAttribute);
        self::assertSame('CustomSchema', $schemaAttribute->name);
        self::assertNull(SchemaAttributeReader::findAttributeInstance($metadata->attributes, Required::class));
        self::assertNull(SchemaAttributeReader::instantiate(new AttributeMetadata('Missing\\AttributeClass')));

        $generator = new SchemaGenerator($reflection);
        self::assertSame($reflection, $generator->reflectionCache());
        self::assertFalse($generator->isStrict());

        $generator->schemaForClass(AddressDto::class);
        self::assertSame('AddressDto', $generator->componentName(AddressDto::class));
        self::assertNull($generator->componentName('Missing\\Class'));

        self::assertSame([], $generator->schemaForTypeName('MissingTypeName'));
        self::assertSame(1, count($generator->diagnostics()));
        self::assertSame('MissingTypeName', $generator->diagnostics()[0]->subject);

        $int = new TypeMetadata('named', 'int', true, false);
        self::assertSame(['type' => 'integer'], $generator->schemaForTypeMetadata($int));
        $union = new TypeMetadata('union', null, false, true, [
            new TypeMetadata('named', 'string', true, false),
            new TypeMetadata('named', 'int', true, false),
        ]);
        self::assertSame(
            ['oneOf' => [['type' => 'string'], ['type' => 'integer']], 'nullable' => true],
            $generator->schemaForTypeMetadata($union),
        );
        $intersection = new TypeMetadata('intersection', null, false, false, [
            new TypeMetadata('named', AddressDto::class, false, false),
        ]);
        self::assertSame(
            ['allOf' => [['$ref' => '#/components/schemas/AddressDto']]],
            $generator->schemaForTypeMetadata($intersection),
        );

        self::assertSame([], $generator->schemaForTypeName(''));
        self::assertSame('Type name must not be empty', $generator->diagnostics()[1]->message);

        $generator->setStrict(true);
        self::assertTrue($generator->isStrict());
        $this->expectException(SchemaGenerationException::class);
        $generator->schemaForTypeName('MissingTypeName');
    }
}

class InternalParentDto
{
}

final class InternalChildDto extends InternalParentDto
{
}
