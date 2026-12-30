<?php

declare(strict_types=1);

namespace Renesans\Http\Message;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Internal\MessageTrait;

final class Response implements ResponseInterface
{
    use MessageTrait;

    private int $statusCode;

    private string $reasonPhrase;

    /**
     * @param array<string, mixed> $headers
     */
    public function __construct(
        int $status = 200,
        array $headers = [],
        mixed $body = null,
        string $version = '1.1',
        string $reason = '',
    ) {
        if ($status < 100 || $status > 599) {
            throw new InvalidArgumentException('HTTP status code must be between 100 and 599');
        }

        self::assertValidReasonPhrase($reason);
        $this->statusCode = $status;
        $this->reasonPhrase = $reason !== '' ? $reason : ReasonPhrases::get($status);
        $this->initializeMessage($headers, $body, $version);
    }

    /**
     * @internal
     * @param array<string, array{name: string, values: list<string>}> $normalizedHeaders
     */
    public static function fromTrustedParts(
        int $status,
        array $normalizedHeaders,
        mixed $body = null,
        string $version = '1.1',
        string $reason = '',
    ): self {
        $response = new self($status, [], $body, $version, $reason);
        $response->headers = $normalizedHeaders;

        return $response;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function withStatus(int $code, string $reasonPhrase = ''): static
    {
        if ($code < 100 || $code > 599) {
            throw new InvalidArgumentException('HTTP status code must be between 100 and 599');
        }

        self::assertValidReasonPhrase($reasonPhrase);
        $phrase = $reasonPhrase !== '' ? $reasonPhrase : ReasonPhrases::get($code);

        if ($code === $this->statusCode && $phrase === $this->reasonPhrase) {
            return $this;
        }

        $new = clone $this;
        $new->statusCode = $code;
        $new->reasonPhrase = $phrase;
        return $new;
    }

    public function getReasonPhrase(): string
    {
        return $this->reasonPhrase;
    }

    private static function assertValidReasonPhrase(string $reason): void
    {
        if (\preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('HTTP reason phrase must not contain control characters');
        }
    }
}
