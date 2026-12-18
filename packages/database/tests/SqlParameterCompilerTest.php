<?php

declare(strict_types=1);

namespace Renesans\Database\Tests;

require_once __DIR__ . '/DatabaseTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\Exception\DatabaseException;
use Renesans\Database\Internal\SqlParameterCompiler;

final class SqlParameterCompilerTest extends DatabaseTestCase
{
    #[Test]
    public function itCompilesPositionalParameters(): void
    {
        $compiled = SqlParameterCompiler::compile(
            'select * from users where id = ? and name = ?',
            [1, 'alpha'],
        );

        self::assertSame('select * from users where id = ? and name = ?', $compiled['sql']);
        self::assertSame([1, 'alpha'], $compiled['params']);
    }

    #[Test]
    public function itCompilesPositionalParametersAsNumbered(): void
    {
        $compiled = SqlParameterCompiler::compile(
            'select * from users where id = ? and age > ?',
            [1, 18],
            true,
        );

        self::assertSame('select * from users where id = $1 and age > $2', $compiled['sql']);
        self::assertSame([1, 18], $compiled['params']);
    }

    #[Test]
    public function itCompilesNamedParameters(): void
    {
        $compiled = SqlParameterCompiler::compile(
            'select * from users where id = :id and name = :name',
            ['id' => 7, 'name' => 'beta'],
        );

        self::assertSame('select * from users where id = ? and name = ?', $compiled['sql']);
        self::assertSame([7, 'beta'], $compiled['params']);
    }

    #[Test]
    public function itCompilesNamedParametersAsNumbered(): void
    {
        $compiled = SqlParameterCompiler::compile(
            'select * from users where id = :id and name = :name',
            ['id' => 7, 'name' => 'beta'],
            true,
        );

        self::assertSame('select * from users where id = $1 and name = $2', $compiled['sql']);
        self::assertSame([7, 'beta'], $compiled['params']);
    }

    #[Test]
    public function itExpandsRepeatedNamedParameters(): void
    {
        $compiled = SqlParameterCompiler::compile(
            'select :id as a, :name as b, :id as c',
            ['id' => 5, 'name' => 'x'],
            true,
        );

        self::assertSame('select $1 as a, $2 as b, $3 as c', $compiled['sql']);
        self::assertSame([5, 'x', 5], $compiled['params']);
    }

    #[Test]
    public function itIgnoresPlaceholdersInStringsCommentsAndCasts(): void
    {
        $sql = "select '? :name ''quoted'' ??' as literal, value::text, /* ? :ignored */ id -- ? :also\nfrom t where id = :id and tag = 'x'";
        $compiled = SqlParameterCompiler::compile($sql, ['id' => 9]);

        self::assertSame(
            "select '? :name ''quoted'' ??' as literal, value::text, /* ? :ignored */ id -- ? :also\nfrom t where id = ? and tag = 'x'",
            $compiled['sql'],
        );
        self::assertSame([9], $compiled['params']);
    }

    #[Test]
    public function itIgnoresNamedPlaceholdersInDoubleQuotedIdentifiers(): void
    {
        $compiled = SqlParameterCompiler::compile(
            'select "column:name", `other:?` from t where id = :id',
            ['id' => 3],
        );

        self::assertSame('select "column:name", `other:?` from t where id = ?', $compiled['sql']);
        self::assertSame([3], $compiled['params']);
    }

    #[Test]
    public function itHandlesPlaceholdersInsideBlockCommentsWithMultiline(): void
    {
        $compiled = SqlParameterCompiler::compile(
            "select /* multi\n? :x\n*/ ? from t",
            [42],
            true,
        );

        self::assertSame("select /* multi\n? :x\n*/ $1 from t", $compiled['sql']);
        self::assertSame([42], $compiled['params']);
    }

    #[Test]
    public function itRejectsMixingPositionalAndNamedParameters(): void
    {
        $this->expectException(DatabaseException::class);

        SqlParameterCompiler::compile('select ? , :name', [1, 'x']);
    }

    #[Test]
    public function itRejectsMixingNamedThenPositionalParameters(): void
    {
        $this->expectException(DatabaseException::class);

        SqlParameterCompiler::compile('select :name, ?', ['name' => 'x']);
    }

    #[Test]
    public function itRejectsMissingNamedParameter(): void
    {
        $this->expectException(DatabaseException::class);

        SqlParameterCompiler::compile('select :id, :name', ['id' => 1]);
    }

    #[Test]
    public function itRejectsExtraNamedParameter(): void
    {
        $this->expectException(DatabaseException::class);

        SqlParameterCompiler::compile('select :id', ['id' => 1, 'extra' => 2]);
    }

    #[Test]
    public function itRejectsMissingPositionalParameter(): void
    {
        $this->expectException(DatabaseException::class);

        SqlParameterCompiler::compile('select ?, ?', [1]);
    }

    #[Test]
    public function itRejectsExtraPositionalParameter(): void
    {
        $this->expectException(DatabaseException::class);

        SqlParameterCompiler::compile('select ?', [1, 2]);
    }

    #[Test]
    public function itRejectsAssociativeParamsForPositionalPlaceholders(): void
    {
        $this->expectException(DatabaseException::class);

        SqlParameterCompiler::compile('select ?', ['id' => 1]);
    }

    #[Test]
    public function itRejectsListParamsForNamedPlaceholders(): void
    {
        $this->expectException(DatabaseException::class);

        SqlParameterCompiler::compile('select :id', [1]);
    }

    #[Test]
    public function itLeavesSqlWithoutPlaceholdersUntouched(): void
    {
        $compiled = SqlParameterCompiler::compile('select 1', []);

        self::assertSame('select 1', $compiled['sql']);
        self::assertSame([], $compiled['params']);
    }

    #[Test]
    public function itHandlesEmptyParamsWithPostgresCastsAndQuotedText(): void
    {
        $sql = "select '?' as marker, 1::int as value";
        $compiled = SqlParameterCompiler::compile($sql, []);

        self::assertSame($sql, $compiled['sql']);
        self::assertSame([], $compiled['params']);
    }

    #[Test]
    public function itCompilesNamedParametersInSimpleFastPathQueryWithCasts(): void
    {
        $compiled = SqlParameterCompiler::compile(
            'select :id, value::text from t where name = :name',
            ['id' => 5, 'name' => 'x'],
            true,
        );

        self::assertSame('select $1, value::text from t where name = $2', $compiled['sql']);
        self::assertSame([5, 'x'], $compiled['params']);
    }

    #[Test]
    public function itIgnoresPositionalPlaceholdersInsideLineComments(): void
    {
        $sql = "select 1 -- ?\n";

        $compiled = SqlParameterCompiler::compile($sql, []);

        self::assertSame($sql, $compiled['sql']);
        self::assertSame([], $compiled['params']);
    }
}
