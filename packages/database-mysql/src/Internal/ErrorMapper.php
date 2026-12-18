<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Internal;

use Renesans\Database\Exception\DatabaseException;
use Renesans\Database\Exception\DeadlockException;
use Renesans\Database\Exception\ForeignKeyConstraintViolationException;
use Renesans\Database\Exception\QueryException;
use Renesans\Database\Exception\UniqueConstraintViolationException;

final class ErrorMapper
{
    private function __construct()
    {
    }

    public static function map(int $code, string $sqlState, string $message, ?string $sql): DatabaseException
    {
        $statePart = $sqlState !== '' ? ' (' . $sqlState . ')' : '';
        $fullMessage = sprintf('MySQL error %d%s: %s', $code, $statePart, $message);

        if ($sql !== null) {
            $fullMessage .= ' [SQL: ' . $sql . ']';
        }

        return match ($code) {
            1062 => new UniqueConstraintViolationException($fullMessage, $sql),
            1451, 1452 => new ForeignKeyConstraintViolationException($fullMessage, $sql),
            1213, 1205 => new DeadlockException($fullMessage, $sql),
            default => new QueryException($fullMessage, $sql),
        };
    }

    public static function mapPacket(string $payload, ?string $sql): DatabaseException
    {
        $error = Handshake::parseErrPacket($payload);

        return self::map($error['code'], $error['sqlState'], $error['message'], $sql);
    }
}
