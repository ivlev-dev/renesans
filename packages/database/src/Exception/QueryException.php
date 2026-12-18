<?php

declare(strict_types=1);

namespace Renesans\Database\Exception;

class QueryException extends DatabaseException
{
    public function __construct(
        string $message,
        private readonly ?string $sql = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getSql(): ?string
    {
        return $this->sql;
    }
}
