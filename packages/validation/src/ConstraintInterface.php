<?php

declare(strict_types=1);

namespace Renesans\Validation;

interface ConstraintInterface
{
    public function validate(mixed $value, string $path, ValidationContext $context): void;
}
