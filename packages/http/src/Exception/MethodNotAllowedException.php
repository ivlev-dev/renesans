<?php

declare(strict_types=1);

namespace Renesans\Http\Exception;

class MethodNotAllowedException extends HttpException
{
    /** @var list<string> */
    private readonly array $allowedMethods;

    /**
     * @param list<string> $allowedMethods
     */
    public function __construct(
        array $allowedMethods = [],
        string $message = 'Method Not Allowed',
        ?\Throwable $previous = null,
    ) {
        $this->allowedMethods = \array_map(
            static fn (mixed $method): string => \strtoupper(\trim((string) $method)),
            $allowedMethods,
        );

        $headers = $this->allowedMethods === [] ? [] : ['Allow' => \implode(', ', $this->allowedMethods)];

        parent::__construct(405, $message, $headers, $previous);
    }

    /**
     * @return list<string>
     */
    public function getAllowedMethods(): array
    {
        return $this->allowedMethods;
    }
}
