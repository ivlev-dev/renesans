<?php

declare(strict_types=1);

namespace Renesans\Http\Routing;

/**
 * Validates a mapped request payload. Renesans\Validation\Validator::validateOrThrow()
 * matches this contract and can be passed as a duck-typed validator.
 */
interface PayloadValidatorInterface
{
    public function validate(object $payload): void;
}
