<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Exception;

final class CommandException extends MongoException
{
    public function __construct(
        string $message,
        int $code = 0,
        private readonly ?string $codeName = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function getCodeName(): ?string
    {
        return $this->codeName;
    }

    /**
     * @param array<string, mixed> $response
     */
    public static function fromResponse(array $response, int $fallbackCode = 0): self
    {
        $message = isset($response['errmsg']) && is_string($response['errmsg'])
            ? $response['errmsg']
            : 'MongoDB command failed';

        $code = isset($response['code']) && is_int($response['code'])
            ? $response['code']
            : $fallbackCode;

        $codeName = isset($response['codeName']) && is_string($response['codeName'])
            ? $response['codeName']
            : null;

        $text = $codeName !== null
            ? sprintf('%s (%s, code %d)', $message, $codeName, $code)
            : sprintf('%s (code %d)', $message, $code);

        return new self($text, $code, $codeName);
    }
}
