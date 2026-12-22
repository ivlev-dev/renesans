<?php

declare(strict_types=1);

namespace Renesans\Validation\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\Exception\QueryException;
use Renesans\Validation\DatabasePresenceChecker;
use Renesans\Validation\Tests\Fixtures\RecordingConnection;
use stdClass;
use Throwable;
use UnexpectedValueException;

final class DatabasePresenceCheckerTest extends TestCase
{
    #[Test]
    public function existsQueriesWithDialectSpecificQuotingAndParameters(): void
    {
        $cases = [
            'sqlite' => 'SELECT 1 FROM "users" WHERE "email" = ? LIMIT 1',
            'sqlite3' => 'SELECT 1 FROM "users" WHERE "email" = ? LIMIT 1',
            'pgsql' => 'SELECT 1 FROM "users" WHERE "email" = ? LIMIT 1',
            'postgres' => 'SELECT 1 FROM "users" WHERE "email" = ? LIMIT 1',
            'PostgreSQL' => 'SELECT 1 FROM "users" WHERE "email" = ? LIMIT 1',
            'mysql' => 'SELECT 1 FROM `users` WHERE `email` = ? LIMIT 1',
            'mariadb' => 'SELECT 1 FROM `users` WHERE `email` = ? LIMIT 1',
            ' MySQL ' => 'SELECT 1 FROM `users` WHERE `email` = ? LIMIT 1',
        ];

        foreach ($cases as $driver => $expectedSql) {
            $connection = new RecordingConnection([['found' => 1]], $driver);
            $checker = new DatabasePresenceChecker($connection);

            self::assertTrue($checker->exists('users', 'email', 'alice@example.com'));

            self::assertCount(1, $connection->queries);
            self::assertSame($expectedSql, $connection->queries[0]['sql']);
            self::assertSame(['alice@example.com'], $connection->queries[0]['params']);
        }
    }

    #[Test]
    public function existsReturnsFalseWhenNoRowMatches(): void
    {
        $connection = new RecordingConnection([], 'sqlite');
        $checker = new DatabasePresenceChecker($connection);

        self::assertFalse($checker->exists('users', 'email', 'missing@example.com'));
        self::assertSame(
            [['sql' => 'SELECT 1 FROM "users" WHERE "email" = ? LIMIT 1', 'params' => ['missing@example.com']]],
            $connection->queries,
        );
    }

    #[Test]
    public function quotesDottedIdentifiersSegmentBySegment(): void
    {
        $connection = new RecordingConnection([], 'pgsql');
        $checker = new DatabasePresenceChecker($connection);

        self::assertFalse($checker->exists('public.users', 'users.email', 'x'));

        self::assertSame(
            'SELECT 1 FROM "public"."users" WHERE "users"."email" = ? LIMIT 1',
            $connection->queries[0]['sql'],
        );

        $mysqlConnection = new RecordingConnection([], 'mysql');
        $mysqlChecker = new DatabasePresenceChecker($mysqlConnection);

        self::assertFalse($mysqlChecker->exists('app.users', 'email', 'x'));

        self::assertSame(
            'SELECT 1 FROM `app`.`users` WHERE `email` = ? LIMIT 1',
            $mysqlConnection->queries[0]['sql'],
        );
    }

    #[Test]
    public function explicitDriverOverridesConnectionDriverName(): void
    {
        $connection = new RecordingConnection([], 'pool');
        $checker = new DatabasePresenceChecker($connection, 'mysql');

        self::assertSame('mysql', $checker->driver());
        self::assertFalse($checker->exists('users', 'email', 'x'));
        self::assertSame('SELECT 1 FROM `users` WHERE `email` = ? LIMIT 1', $connection->queries[0]['sql']);
    }

    #[Test]
    public function rejectsUnsupportedDrivers(): void
    {
        foreach (['oracle', 'mssql', 'pool', '', '   '] as $driver) {
            $this->assertInvalidArgument(
                static fn (): DatabasePresenceChecker => new DatabasePresenceChecker(
                    new RecordingConnection([], $driver),
                ),
                'Unsupported database driver',
            );
        }
    }

    #[Test]
    public function rejectsInvalidIdentifiersWithoutQuerying(): void
    {
        $invalidIdentifiers = [
            '',
            ' ',
            'users; DROP TABLE users',
            'users"',
            'users`',
            'users--',
            'users WHERE 1=1',
            'users/*comment*/',
            'users.',
            '.users',
            'users..schema',
            '1users',
            'us ers',
            "users\n",
            'users)',
        ];

        foreach ($invalidIdentifiers as $identifier) {
            $connection = new RecordingConnection([], 'sqlite');
            $checker = new DatabasePresenceChecker($connection);

            $this->assertInvalidArgument(static fn (): bool => $checker->exists($identifier, 'email', 'x'));
            $this->assertInvalidArgument(static fn (): bool => $checker->exists('users', $identifier, 'x'));
            $this->assertInvalidArgument(
                static fn (): bool => $checker->exists('users', 'email', 'x', $identifier, 1),
            );
            $this->assertInvalidArgument(
                static fn (): int => $checker->count('users', 'email', 'x', $identifier, 1),
            );

            self::assertSame([], $connection->queries);
        }
    }

    #[Test]
    public function bindsMaliciousValuesInsteadOfInterpolating(): void
    {
        $payload = "x' OR '1'='1' --";
        $connection = new RecordingConnection([], 'sqlite');
        $checker = new DatabasePresenceChecker($connection);

        self::assertFalse($checker->exists('users', 'email', $payload));

        $query = $connection->queries[0];
        self::assertSame('SELECT 1 FROM "users" WHERE "email" = ? LIMIT 1', $query['sql']);
        self::assertStringNotContainsString($payload, $query['sql']);
        self::assertSame([$payload], $query['params']);
    }

    #[Test]
    public function appliesIgnoreClauseOnlyWhenColumnAndValueAreNonNull(): void
    {
        $connection = new RecordingConnection([], 'pgsql');
        $checker = new DatabasePresenceChecker($connection);

        self::assertFalse($checker->exists('users', 'email', 'a@example.com', 'id', 42));
        self::assertSame(
            'SELECT 1 FROM "users" WHERE "email" = ? AND "id" <> ? LIMIT 1',
            $connection->queries[0]['sql'],
        );
        self::assertSame(['a@example.com', 42], $connection->queries[0]['params']);

        self::assertFalse($checker->exists('users', 'email', 'a@example.com', 'id', null));
        self::assertSame(
            'SELECT 1 FROM "users" WHERE "email" = ? LIMIT 1',
            $connection->queries[1]['sql'],
        );
        self::assertSame(['a@example.com'], $connection->queries[1]['params']);

        self::assertFalse($checker->exists('users', 'email', 'a@example.com', null, 42));
        self::assertSame(
            'SELECT 1 FROM "users" WHERE "email" = ? LIMIT 1',
            $connection->queries[2]['sql'],
        );
        self::assertSame(['a@example.com'], $connection->queries[2]['params']);

        self::assertFalse($checker->exists('users', 'email', 'a@example.com', 'tenant_id', '7'));
        self::assertSame(
            'SELECT 1 FROM "users" WHERE "email" = ? AND "tenant_id" <> ? LIMIT 1',
            $connection->queries[3]['sql'],
        );
        self::assertSame(['a@example.com', '7'], $connection->queries[3]['params']);
    }

    #[Test]
    public function nullValueUsesIsNullWithoutParameters(): void
    {
        $connection = new RecordingConnection([['found' => 1]], 'sqlite');
        $checker = new DatabasePresenceChecker($connection);

        self::assertTrue($checker->exists('users', 'email', null));

        self::assertSame('SELECT 1 FROM "users" WHERE "email" IS NULL LIMIT 1', $connection->queries[0]['sql']);
        self::assertSame([], $connection->queries[0]['params']);

        $ignoredConnection = new RecordingConnection([], 'sqlite');
        $ignoredChecker = new DatabasePresenceChecker($ignoredConnection);
        self::assertFalse($ignoredChecker->exists('users', 'email', null, 'id', 5));
        self::assertSame(
            'SELECT 1 FROM "users" WHERE "email" IS NULL AND "id" <> ? LIMIT 1',
            $ignoredConnection->queries[0]['sql'],
        );
        self::assertSame([5], $ignoredConnection->queries[0]['params']);
    }

    #[Test]
    public function rejectsUnbindableValuesWithoutQuerying(): void
    {
        $resource = fopen('php://memory', 'r');
        self::assertIsResource($resource);

        $invalidValues = [[], new stdClass(), $resource, NAN, INF, -INF];

        try {
            foreach ($invalidValues as $invalidValue) {
                $connection = new RecordingConnection([], 'sqlite');
                $checker = new DatabasePresenceChecker($connection);

                $this->assertInvalidArgument(
                    static fn (): bool => $checker->exists('users', 'email', $invalidValue),
                    'must be a scalar or null',
                );
                $this->assertInvalidArgument(
                    static fn (): bool => $checker->exists('users', 'email', 'x', 'id', $invalidValue),
                    'must be a scalar or null',
                );
                self::assertSame([], $connection->queries);
            }
        } finally {
            fclose($resource);
        }
    }

    #[Test]
    public function propagatesDatabaseErrorsInsteadOfReturningNotFound(): void
    {
        $error = new QueryException('Database is unavailable', 'SELECT 1 FROM "users"');
        $connection = new RecordingConnection([], 'sqlite', $error);
        $checker = new DatabasePresenceChecker($connection);

        try {
            $checker->exists('users', 'email', 'a@example.com');
            self::fail('Expected database error to propagate');
        } catch (QueryException $caught) {
            self::assertSame($error, $caught);
        }

        try {
            $checker->count('users', 'email', 'a@example.com');
            self::fail('Expected database error to propagate');
        } catch (QueryException $caught) {
            self::assertSame($error, $caught);
        }
    }

    #[Test]
    public function countReturnsIntegerAndBuildsCountQuery(): void
    {
        $cases = [
            [3, 3],
            ['4', 4],
            [5.0, 5],
        ];

        foreach ($cases as [$scalar, $expected]) {
            $connection = new RecordingConnection([['total' => $scalar]], 'pgsql');
            $checker = new DatabasePresenceChecker($connection);

            self::assertSame($expected, $checker->count('users', 'email', 'a@example.com', 'id', 7));
            self::assertSame(
                'SELECT COUNT(*) FROM "users" WHERE "email" = ? AND "id" <> ?',
                $connection->queries[0]['sql'],
            );
            self::assertSame(['a@example.com', 7], $connection->queries[0]['params']);
        }
    }

    #[Test]
    public function countRejectsNonIntegerDatabaseResults(): void
    {
        $invalidRows = [
            [['total' => 'abc']],
            [['total' => -1]],
            [['total' => 1.5]],
            [['total' => null]],
            [],
        ];

        foreach ($invalidRows as $rows) {
            $connection = new RecordingConnection($rows, 'sqlite');
            $checker = new DatabasePresenceChecker($connection);

            try {
                $checker->count('users', 'email', 'a@example.com');
                self::fail('Expected UnexpectedValueException');
            } catch (UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function assertInvalidArgument(callable $callback, string $messagePart = ''): void
    {
        try {
            $callback();
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $exception) {
            if ($messagePart !== '') {
                self::assertStringContainsString($messagePart, $exception->getMessage());
            }

            $this->addToAssertionCount(1);
        } catch (Throwable $throwable) {
            self::fail('Expected InvalidArgumentException, got ' . $throwable::class . ': ' . $throwable->getMessage());
        }
    }
}
