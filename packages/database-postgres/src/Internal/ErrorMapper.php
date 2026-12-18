<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Internal;

use Renesans\Database\Exception\DatabaseException;
use Renesans\Database\Exception\DeadlockException;
use Renesans\Database\Exception\ForeignKeyConstraintViolationException;
use Renesans\Database\Exception\QueryException;
use Renesans\Database\Exception\UniqueConstraintViolationException;

final class ErrorMapper
{
    /**
     * @param array<string, string> $fields
     */
    public static function fromFields(array $fields, ?string $sql = null): DatabaseException
    {
        $state = $fields['C'] ?? 'XX000';
        $message = $fields['M'] ?? 'Unknown PostgreSQL error';
        $detail = $fields['D'] ?? '';
        $text = \sprintf('SQLSTATE %s: %s', $state, $message);

        if ($detail !== '') {
            $text .= ' (' . $detail . ')';
        }

        return match ($state) {
            '23505' => new UniqueConstraintViolationException($text, $sql),
            '23503' => new ForeignKeyConstraintViolationException($text, $sql),
            '40001', '40P01' => new DeadlockException($text, $sql),
            default => new QueryException($text, $sql),
        };
    }
}
