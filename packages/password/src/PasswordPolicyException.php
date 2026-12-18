<?php

declare(strict_types=1);

namespace Renesans\Password;

use Throwable;

final class PasswordPolicyException extends PasswordException
{
    public function __construct(
        private readonly PasswordPolicyResult $result,
        ?string $message = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            $message ?? 'Password does not meet policy requirements: ' . implode(' ', $result->getErrors()),
            0,
            $previous,
        );
    }

    public function getResult(): PasswordPolicyResult
    {
        return $this->result;
    }

    /**
     * @return list<string>
     */
    public function getErrors(): array
    {
        return $this->result->getErrors();
    }
}
