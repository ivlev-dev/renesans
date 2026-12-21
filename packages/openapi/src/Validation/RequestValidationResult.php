<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Validation;

use Psr\Http\Message\ServerRequestInterface;

final readonly class RequestValidationResult
{
    /**
     * @param list<ValidationError> $errors
     */
    public function __construct(
        public bool $matched,
        public ?string $operationId,
        public ?string $pathTemplate,
        public ?string $method,
        public array $errors,
        public ServerRequestInterface $request,
    ) {
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    /**
     * @return list<ValidationError>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * Builds a field => messages map compatible with RFC 9457 Problem Details.
     *
     * @return array<string, list<string>>
     */
    public function errorsByField(): array
    {
        $map = [];

        foreach ($this->errors as $error) {
            $key = $error->field !== '' ? $error->field : $error->pointer;
            $map[$key][] = $error->message;
        }

        return $map;
    }
}
