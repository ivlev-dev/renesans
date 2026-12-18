<?php

declare(strict_types=1);

namespace Renesans\Reflection\Tests;

require_once __DIR__ . '/Fixtures/autoload.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Reflection\ReflectionCache;
use Renesans\Reflection\Tests\Fixtures\FixtureStatus;
use Renesans\Reflection\Tests\Fixtures\ParentTypeFixture;
use Renesans\Reflection\Tests\Fixtures\PromotedFixture;
use Renesans\Reflection\Tests\Fixtures\SimpleA;
use Renesans\Reflection\Tests\Fixtures\SimpleB;
use Renesans\Reflection\Tests\Fixtures\TypesFixture;

final class TypesAndParametersTest extends TestCase
{
    #[Test]
    public function itDescribesBuiltinAndClassNamedTypes(): void
    {
        $cache = new ReflectionCache();
        $method = $cache->method(TypesFixture::class, 'builtins');

        $expectedBuiltins = [
            'i' => 'int',
            's' => 'string',
            'b' => 'bool',
            'f' => 'float',
            'a' => 'array',
            'o' => 'object',
            'c' => 'callable',
            'it' => 'iterable',
        ];

        foreach ($method->parameters as $parameter) {
            self::assertSame($parameter->position, $method->parameters[$parameter->position]->position);
            self::assertNotNull($parameter->type);
            self::assertSame('named', $parameter->type->kind);
            self::assertSame($parameter->type->name, $parameter->type->getName());
            self::assertSame([], $parameter->type->members);

            if (isset($expectedBuiltins[$parameter->name])) {
                self::assertSame($expectedBuiltins[$parameter->name], $parameter->type->name);
                self::assertTrue($parameter->type->isBuiltin);
                self::assertFalse($parameter->type->isClass());
                self::assertSame([], $parameter->type->getClassNames());
            }
        }

        $mixed = $method->parameters[8]->type;
        self::assertNotNull($mixed);
        self::assertSame('mixed', $mixed->name);
        self::assertTrue($mixed->isBuiltin);
        self::assertTrue($mixed->allowsNull);
        self::assertFalse($mixed->isClass());

        $nullable = $method->parameters[9]->type;
        self::assertNotNull($nullable);
        self::assertSame('string', $nullable->name);
        self::assertTrue($nullable->isBuiltin);
        self::assertTrue($nullable->allowsNull);

        $return = $method->returnType;
        self::assertNotNull($return);
        self::assertSame('void', $return->name);
        self::assertTrue($return->isBuiltin);

        $classes = $cache->method(TypesFixture::class, 'classes');
        $first = $classes->parameters[0]->type;
        self::assertNotNull($first);
        self::assertSame(SimpleA::class, $first->name);
        self::assertFalse($first->isBuiltin);
        self::assertTrue($first->isClass());
        self::assertSame([SimpleA::class], $first->getClassNames());
        self::assertFalse($first->allowsNull);

        $second = $classes->parameters[1]->type;
        self::assertNotNull($second);
        self::assertSame(SimpleB::class, $second->name);
        self::assertFalse($second->isBuiltin);
        self::assertTrue($second->isClass());
        self::assertTrue($second->allowsNull);
        self::assertTrue($classes->parameters[1]->isOptional);
        self::assertTrue($classes->parameters[1]->hasDefaultValue);
        self::assertNull($classes->parameters[1]->defaultValue);
    }

    #[Test]
    public function itDescribesUnionIntersectionAndRelativeTypes(): void
    {
        $cache = new ReflectionCache();

        $union = $cache->method(TypesFixture::class, 'union');
        $unionType = $union->parameters[0]->type;
        self::assertNotNull($unionType);
        self::assertSame('union', $unionType->kind);
        self::assertNull($unionType->name);
        self::assertNull($unionType->getName());
        self::assertFalse($unionType->isBuiltin);
        self::assertFalse($unionType->isClass());
        self::assertTrue($unionType->allowsNull);
        self::assertCount(3, $unionType->members);
        self::assertSame([SimpleA::class, SimpleB::class], $unionType->getClassNames());
        self::assertSame('null', $unionType->members[2]->name);
        self::assertTrue($unionType->members[2]->isBuiltin);

        $unionReturn = $union->returnType;
        self::assertNotNull($unionReturn);
        self::assertSame('union', $unionReturn->kind);
        self::assertFalse($unionReturn->allowsNull);
        self::assertSame([SimpleA::class, SimpleB::class], $unionReturn->getClassNames());

        $intersection = $cache->method(TypesFixture::class, 'intersection');
        $intersectionType = $intersection->parameters[0]->type;
        self::assertNotNull($intersectionType);
        self::assertSame('intersection', $intersectionType->kind);
        self::assertNull($intersectionType->name);
        self::assertFalse($intersectionType->isBuiltin);
        self::assertFalse($intersectionType->allowsNull);
        self::assertFalse($intersectionType->isClass());
        self::assertCount(2, $intersectionType->members);
        self::assertSame([SimpleA::class, SimpleB::class], $intersectionType->getClassNames());

        $relatives = $cache->method(TypesFixture::class, 'relatives');
        $selfType = $relatives->parameters[0]->type;
        self::assertNotNull($selfType);
        self::assertSame('self', $selfType->name);
        self::assertFalse($selfType->isBuiltin);
        self::assertFalse($selfType->isClass());
        self::assertSame(['self'], $selfType->getClassNames());

        $staticType = $relatives->returnType;
        self::assertNotNull($staticType);
        self::assertSame('static', $staticType->name);
        self::assertFalse($staticType->isBuiltin);
        self::assertFalse($staticType->isClass());
        self::assertSame(['static'], $staticType->getClassNames());

        $parentType = $cache->method(ParentTypeFixture::class, 'parentType')->returnType;
        self::assertNotNull($parentType);
        self::assertSame('parent', $parentType->name);
        self::assertFalse($parentType->isBuiltin);
        self::assertFalse($parentType->isClass());
        self::assertSame(['parent'], $parentType->getClassNames());

        $parentParamType = $cache->method(ParentTypeFixture::class, 'parentParam')->parameters[0]->type;
        self::assertNotNull($parentParamType);
        self::assertSame('parent', $parentParamType->name);
        self::assertFalse($parentParamType->allowsNull);

        $selfProperty = $cache->property(ParentTypeFixture::class, 'selfProperty');
        self::assertNotNull($selfProperty->type);
        self::assertSame('self', $selfProperty->type->name);
        self::assertTrue($selfProperty->type->allowsNull);
        self::assertFalse($selfProperty->type->isBuiltin);
        self::assertSame(['self'], $selfProperty->type->getClassNames());
    }

    #[Test]
    public function itDescribesVariadicOptionalAndDefaultValues(): void
    {
        $cache = new ReflectionCache();

        $variadic = $cache->method(TypesFixture::class, 'variadic');
        self::assertCount(2, $variadic->parameters);
        self::assertSame('head', $variadic->parameters[0]->name);
        self::assertFalse($variadic->parameters[0]->isVariadic);
        self::assertSame(0, $variadic->parameters[0]->position);
        self::assertSame('rest', $variadic->parameters[1]->name);
        self::assertTrue($variadic->parameters[1]->isVariadic);
        self::assertSame('int', $variadic->parameters[1]->type?->name);
        self::assertSame(1, $variadic->parameters[1]->position);

        $optional = $cache->method(TypesFixture::class, 'optional');
        $a = $optional->parameters[0];
        self::assertFalse($a->isOptional);
        self::assertFalse($a->hasDefaultValue);
        self::assertNull($a->defaultValue);
        self::assertFalse($a->allowsNull);

        $b = $optional->parameters[1];
        self::assertTrue($b->isOptional);
        self::assertTrue($b->hasDefaultValue);
        self::assertSame(10, $b->defaultValue);
        self::assertFalse($b->allowsNull);

        $c = $optional->parameters[2];
        self::assertTrue($c->isOptional);
        self::assertTrue($c->hasDefaultValue);
        self::assertNull($c->defaultValue);
        self::assertTrue($c->allowsNull);

        $defaults = $cache->method(TypesFixture::class, 'defaults');
        self::assertSame(1, $defaults->parameters[0]->defaultValue);
        self::assertSame('abc', $defaults->parameters[1]->defaultValue);
        self::assertSame(['a' => 1], $defaults->parameters[2]->defaultValue);
        self::assertInstanceOf(FixtureStatus::class, $defaults->parameters[3]->defaultValue);
        self::assertSame(FixtureStatus::Inactive, $defaults->parameters[3]->defaultValue);
        self::assertSame(42, $defaults->parameters[4]->defaultValue);
        self::assertTrue($defaults->parameters[4]->hasDefaultValue);
    }

    #[Test]
    public function itDescribesMethodAndParameterAttributesAndReferenceReturns(): void
    {
        $cache = new ReflectionCache();

        $method = $cache->method(TypesFixture::class, 'attributedMethod');
        self::assertCount(1, $method->attributes);
        $attribute = $method->attributes[0];
        self::assertSame('Renesans\\Reflection\\Tests\\Fixtures\\MarkerAttribute', $attribute->name);
        self::assertSame('method', $attribute->getArgument(0));
        self::assertSame(7, $attribute->getArgument('priority'));
        self::assertSame('fallback', $attribute->getArgument('missing', 'fallback'));
        $instance = $attribute->instantiate();
        self::assertInstanceOf('Renesans\\Reflection\\Tests\\Fixtures\\MarkerAttribute', $instance);

        $withParams = $cache->method(TypesFixture::class, 'attributeParams');
        self::assertCount(1, $withParams->parameters);
        $parameter = $withParams->parameters[0];
        self::assertSame('tag', $parameter->name);
        self::assertCount(1, $parameter->attributes);
        self::assertSame('p', $parameter->attributes[0]->getArgument(0));
        self::assertSame(4, $parameter->attributes[0]->getArgument('priority'));
        self::assertInstanceOf('Renesans\\Reflection\\Tests\\Fixtures\\MarkerAttribute', $parameter->attributes[0]->instantiate());

        $reference = $cache->method(TypesFixture::class, 'returnsReference');
        self::assertTrue($reference->returnsReference);
        self::assertSame('array', $reference->returnType?->name);
    }

    #[Test]
    public function itDescribesPromotedProperties(): void
    {
        $cache = new ReflectionCache();
        $metadata = $cache->class(PromotedFixture::class);

        $id = $metadata->getProperty('id');
        self::assertNotNull($id);
        self::assertTrue($id->isPromoted);
        self::assertTrue($id->isReadonly);
        self::assertTrue($id->isPublic);
        self::assertFalse($id->hasDefaultValue);
        self::assertNull($id->defaultValue);
        self::assertSame('string', $id->type?->name);
        self::assertCount(1, $id->attributes);
        self::assertSame('promoted', $id->attributes[0]->getArgument(0));

        $count = $metadata->getProperty('count');
        self::assertNotNull($count);
        self::assertTrue($count->isPromoted);
        self::assertFalse($count->isReadonly);
        self::assertTrue($count->hasDefaultValue);
        self::assertSame(3, $count->defaultValue);

        $label = $metadata->getProperty('label');
        self::assertNotNull($label);
        self::assertTrue($label->isProtected);
        self::assertTrue($label->type?->allowsNull);
        self::assertTrue($label->hasDefaultValue);
        self::assertNull($label->defaultValue);

        $options = $metadata->getProperty('options');
        self::assertNotNull($options);
        self::assertTrue($options->isPrivate);
        self::assertTrue($options->hasDefaultValue);
        self::assertSame(['a' => true], $options->defaultValue);

        $status = $metadata->getProperty('status');
        self::assertNotNull($status);
        self::assertSame(FixtureStatus::Active, $status->defaultValue);
        self::assertSame(FixtureStatus::class, $status->type?->name);

        self::assertNotNull($metadata->constructor);
        foreach ($metadata->constructor->parameters as $parameter) {
            self::assertTrue($parameter->isPromoted);
        }

        $fromCache = $cache->property(PromotedFixture::class, 'count');
        self::assertSame($count, $fromCache);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function builtinTypeProvider(): iterable
    {
        yield 'int' => ['int'];
        yield 'string' => ['string'];
        yield 'bool' => ['bool'];
    }

    #[Test]
    #[DataProvider('builtinTypeProvider')]
    public function itKeepsBuiltinTypeNames(string $typeName): void
    {
        $cache = new ReflectionCache();
        $types = [
            'int' => TypesFixture::class . '::defaults',
            'string' => TypesFixture::class . '::optional',
            'bool' => TypesFixture::class . '::builtins',
        ];

        [$class, $methodName] = explode('::', $types[$typeName]);
        $method = $cache->method($class, $methodName);
        $found = false;
        foreach ($method->parameters as $parameter) {
            if ($parameter->type?->name === $typeName) {
                $found = true;
                self::assertTrue($parameter->type->isBuiltin);
            }
        }
        self::assertTrue($found, 'Type ' . $typeName . ' not found');
    }
}
