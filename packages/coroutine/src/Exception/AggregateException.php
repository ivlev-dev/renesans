<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Exception;

final class AggregateException extends CoroutineException
{
    /** @var array<int|string, \Throwable> */
    private readonly array $exceptions;

    /**
     * @param array<int|string, \Throwable> $exceptions
     */
    public function __construct(
        array $exceptions = [],
        ?string $message = null,
        ?\Throwable $previous = null,
    ) {
        $this->exceptions = $exceptions;

        parent::__construct($message ?? 'All futures were rejected', 0, $previous);
    }

    /**
     * @return array<int|string, \Throwable>
     */
    public function getExceptions(): array
    {
        return $this->exceptions;
    }
}
