<?php

declare(strict_types=1);

namespace Renesans\Validation;

use RuntimeException;

final class ValidationException extends RuntimeException
{
    private readonly ValidationResult $result;

    public function __construct(ValidationResult $result, string $message = '')
    {
        $this->result = $result;

        if ($message === '') {
            $count = $result->count();
            $message = sprintf(
                'Validation failed with %d violation%s',
                $count,
                $count === 1 ? '' : 's',
            );
        }

        parent::__construct($message);
    }

    public function getResult(): ValidationResult
    {
        return $this->result;
    }

    /**
     * @return list<Violation>
     */
    public function getViolations(): array
    {
        return $this->result->getViolations();
    }

    /**
     * @return array<string, list<string>>
     */
    public function getErrors(): array
    {
        return $this->result->getErrors();
    }

    /**
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        return $this->result->getErrors();
    }

    /**
     * Structured field => messages map suitable for an HTTP 422 JSON body.
     *
     * @return array<string, list<string>>
     */
    public function toArray(): array
    {
        return $this->result->getErrors();
    }
}
