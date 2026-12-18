<?php

declare(strict_types=1);

namespace Renesans\Database\Sqlite\Internal;

use Renesans\Database\Exception\DeadlockException;
use Renesans\Database\Exception\ForeignKeyConstraintViolationException;
use Renesans\Database\Exception\QueryException;
use Renesans\Database\Exception\UniqueConstraintViolationException;

final class ErrorMapper
{
    public static function map(string $message, string $sql): QueryException
    {
        $normalized = \strtolower($message);

        if (\str_contains($normalized, 'unique constraint failed')) {
            return new UniqueConstraintViolationException($message, $sql);
        }

        if (\str_contains($normalized, 'foreign key constraint failed')) {
            return new ForeignKeyConstraintViolationException($message, $sql);
        }

        if (
            \str_contains($normalized, 'database is locked')
            || \str_contains($normalized, 'database table is locked')
            || \str_contains($normalized, 'busy')
        ) {
            return new DeadlockException($message, $sql);
        }

        return new QueryException($message, $sql);
    }

    /**
     * @param array<string, mixed> $response
     */
    public static function fromResponse(array $response, string $sql): QueryException
    {
        $message = isset($response['message']) && \is_string($response['message'])
            ? $response['message']
            : 'SQLite query failed';

        return self::map($message, $sql);
    }
}
