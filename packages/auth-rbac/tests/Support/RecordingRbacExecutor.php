<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac\Tests\Support;

use Closure;
use Renesans\Auth\Rbac\RbacSqlExecutorInterface;
use RuntimeException;

final class RecordingRbacExecutor implements RbacSqlExecutorInterface
{
    /**
     * @var list<array{method: string, sql: string, params: array<int|string, mixed>}>
     */
    public array $queries = [];

    /**
     * @param (Closure(string, array<int|string, mixed>): bool)|null $failOnExecute
     */
    public function __construct(
        private readonly RbacSqlExecutorInterface $inner,
        private readonly ?Closure $failOnExecute = null,
    ) {
    }

    public function select(string $sql, array $params = []): array
    {
        $this->queries[] = ['method' => 'select', 'sql' => $sql, 'params' => $params];

        return $this->inner->select($sql, $params);
    }

    public function execute(string $sql, array $params = []): int
    {
        $this->queries[] = ['method' => 'execute', 'sql' => $sql, 'params' => $params];

        if ($this->failOnExecute !== null && ($this->failOnExecute)($sql, $params)) {
            throw new RuntimeException('Injected RBAC database failure.');
        }

        return $this->inner->execute($sql, $params);
    }

    public function transaction(callable $callback): mixed
    {
        return $this->inner->transaction($callback);
    }

    public function driverName(): string
    {
        return $this->inner->driverName();
    }
}
