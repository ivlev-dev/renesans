<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Tests;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\Postgres\Internal\TypeCodec;

final class TypeCodecTest extends TestCase
{
    #[Test]
    public function encodesScalarParameters(): void
    {
        self::assertNull(TypeCodec::encodeParam(null));
        self::assertSame('t', TypeCodec::encodeParam(true));
        self::assertSame('f', TypeCodec::encodeParam(false));
        self::assertSame('42', TypeCodec::encodeParam(42));
        self::assertSame('-7', TypeCodec::encodeParam(-7));
        self::assertSame('1.5', TypeCodec::encodeParam(1.5));
        self::assertSame('1.0', TypeCodec::encodeParam(1.0));
        self::assertSame('NaN', TypeCodec::encodeParam(\NAN));
        self::assertSame('Infinity', TypeCodec::encodeParam(\INF));
        self::assertSame('-Infinity', TypeCodec::encodeParam(-\INF));
        self::assertSame('hello', TypeCodec::encodeParam('hello'));
    }

    #[Test]
    public function encodesDateTimeAndStringableParameters(): void
    {
        $date = new DateTimeImmutable('2024-01-02 03:04:05.123456', new DateTimeZone('UTC'));
        self::assertSame('2024-01-02 03:04:05.123456+00:00', TypeCodec::encodeParam($date));

        $stringable = new class () implements \Stringable {
            public function __toString(): string
            {
                return 'stringable';
            }
        };
        self::assertSame('stringable', TypeCodec::encodeParam($stringable));
    }

    #[Test]
    public function encodesArrayParameters(): void
    {
        self::assertSame(
            '{1,"a b",NULL,t,{x,"y\"z"}}',
            TypeCodec::encodeParam([1, 'a b', null, true, ['x', 'y"z']]),
        );
        self::assertSame('{1,2}', TypeCodec::encodeParam(['a' => 1, 'b' => 2]));
        self::assertSame('{"","NULL","a\\\\b"}', TypeCodec::encodeParam(['', 'NULL', 'a\\b']));
    }

    #[Test]
    public function rejectsUnsupportedParameter(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TypeCodec::encodeParam(new \stdClass());
    }

    #[Test]
    public function decodesBoolIntegersAndFloats(): void
    {
        self::assertTrue(TypeCodec::decodeValue(TypeCodec::OID_BOOL, 't'));
        self::assertFalse(TypeCodec::decodeValue(TypeCodec::OID_BOOL, 'f'));
        self::assertTrue(TypeCodec::decodeValue(TypeCodec::OID_BOOL, 'true'));
        self::assertSame(42, TypeCodec::decodeValue(TypeCodec::OID_INT4, '42'));
        self::assertSame(-5, TypeCodec::decodeValue(TypeCodec::OID_INT8, '-5'));
        self::assertSame(1.25, TypeCodec::decodeValue(TypeCodec::OID_FLOAT8, '1.25'));
        self::assertNan(TypeCodec::decodeValue(TypeCodec::OID_FLOAT8, 'NaN'));
        self::assertInfinite(TypeCodec::decodeValue(TypeCodec::OID_FLOAT8, 'Infinity'));
    }

    #[Test]
    public function decodesByteaNumericJsonAndFallback(): void
    {
        self::assertSame('hello', TypeCodec::decodeValue(TypeCodec::OID_BYTEA, '\\x68656c6c6f'));
        self::assertSame("a\0b", TypeCodec::decodeValue(TypeCodec::OID_BYTEA, 'a\\000b'));
        self::assertSame('raw', TypeCodec::decodeValue(TypeCodec::OID_BYTEA, 'raw', 1));
        self::assertSame('12.340', TypeCodec::decodeValue(TypeCodec::OID_NUMERIC, '12.340'));
        self::assertSame(
            ['a' => 1, 'b' => [true, null]],
            TypeCodec::decodeValue(TypeCodec::OID_JSONB, '{"a":1,"b":[true,null]}'),
        );
        self::assertSame(['x' => 'y'], TypeCodec::decodeValue(TypeCodec::OID_JSON, '{"x":"y"}'));
        self::assertSame('not json', TypeCodec::decodeValue(TypeCodec::OID_JSON, 'not json'));
        self::assertSame('text', TypeCodec::decodeValue(25, 'text'));
        self::assertNull(TypeCodec::decodeValue(TypeCodec::OID_INT4, null));
    }

    #[Test]
    public function parsesAffectedRowsFromCommandTags(): void
    {
        self::assertSame(3, TypeCodec::parseAffectedRows('INSERT 0 3'));
        self::assertSame(2, TypeCodec::parseAffectedRows('UPDATE 2'));
        self::assertSame(4, TypeCodec::parseAffectedRows('DELETE 4'));
        self::assertSame(10, TypeCodec::parseAffectedRows('SELECT 10'));
        self::assertSame(1, TypeCodec::parseAffectedRows('MERGE 1'));
        self::assertSame(0, TypeCodec::parseAffectedRows('CREATE TABLE'));
        self::assertSame(0, TypeCodec::parseAffectedRows('SET 1'));
        self::assertSame(0, TypeCodec::parseAffectedRows('INSERT 0'));
        self::assertSame(0, TypeCodec::parseAffectedRows(''));
    }
}
