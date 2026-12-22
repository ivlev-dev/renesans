<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Auth\Rbac\ConnectionAccessControlExecutor;
use stdClass;

final class ConnectionAccessControlExecutorTest extends TestCase
{
    #[Test]
    public function adaptsDuckTypedConnectionMethodsToSqlExecutorContract(): void
    {
        $connection = new FakeRbacConnection();
        $executor = new ConnectionAccessControlExecutor($connection);

        self::assertSame('sqlite', $executor->driverName());
        self::assertSame([['id' => 1, 'name' => 'editor']], $executor->select('SELECT id, name FROM roles'));
        self::assertSame(2, $executor->execute('UPDATE roles SET name = ?', ['admin']));
        self::assertSame('done', $executor->transaction(static fn (): string => 'done'));
        self::assertSame(1, $connection->transactionCalls);
        self::assertSame([['mode' => 'select', 'sql' => 'SELECT id, name FROM roles', 'params' => []], ['mode' => 'execute', 'sql' => 'UPDATE roles SET name = ?', 'params' => ['admin']]], $connection->calls);
    }

    #[Test]
    public function rejectsConnectionsWithInvalidShape(): void
    {
        try {
            new ConnectionAccessControlExecutor(new stdClass());
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('query()', $error->getMessage());
        }

        try {
            (new ConnectionAccessControlExecutor(new FakeRbacConnection(invalidResult: true)))->select('SELECT 1');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('rows()', $error->getMessage());
        }

        try {
            (new ConnectionAccessControlExecutor(new FakeRbacConnection(invalidResult: true)))->execute('DELETE FROM roles');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('affectedRows()', $error->getMessage());
        }

        try {
            (new ConnectionAccessControlExecutor(new FakeRbacConnection(badDriver: true)))->driverName();
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('getDriverName()', $error->getMessage());
        }
    }
}

final class FakeRbacConnection
{
    /**
     * @var list<array{mode: string, sql: string, params: array<int|string, mixed>}>
     */
    public array $calls = [];

    public int $transactionCalls = 0;

    public function __construct(
        private readonly bool $invalidResult = false,
        private readonly bool $badDriver = false,
    ) {
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public function query(string $sql, array $params = []): object
    {
        $this->calls[] = ['mode' => 'select', 'sql' => $sql, 'params' => $params];

        if ($this->invalidResult) {
            return new class () {
                public function rows(): string
                {
                    return 'invalid';
                }
            };
        }

        return new class () {
            /**
             * @return list<array<string, mixed>>
             */
            public function rows(): array
            {
                return [['id' => 1, 'name' => 'editor']];
            }
        };
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): object
    {
        $this->calls[] = ['mode' => 'execute', 'sql' => $sql, 'params' => $params];

        if ($this->invalidResult) {
            return new class () {
                public function affectedRows(): string
                {
                    return 'invalid';
                }
            };
        }

        return new class () {
            public function affectedRows(): int
            {
                return 2;
            }
        };
    }

    public function transaction(callable $callback): mixed
    {
        ++$this->transactionCalls;

        return $callback($this);
    }

    public function getDriverName(): string|int
    {
        return $this->badDriver ? 42 : 'sqlite';
    }
}
