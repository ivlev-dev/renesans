<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Renesans\Http\Error\ExceptionMapper;
use Renesans\Http\Message\HttpExceptionInterface;

final class HttpExceptionContractTest extends TestCase
{
    #[Test]
    public function mapsExceptionImplementingContract(): void
    {
        $mapper = new ExceptionMapper();
        $exception = new ContractHttpException(429, 'Too many requests', ['Retry-After' => '30']);

        self::assertSame(429, $mapper->statusFor($exception));

        $response = $mapper->toResponse($exception);

        self::assertInstanceOf(ResponseInterface::class, $response);
        self::assertSame(429, $response->getStatusCode());
        self::assertSame('30', $response->getHeaderLine('Retry-After'));
    }
}

final class ContractHttpException extends RuntimeException implements HttpExceptionInterface
{
    /**
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(
        private readonly int $status,
        string $message,
        private readonly array $headers,
    ) {
        parent::__construct($message);
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    /**
     * @return array<string, string|list<string>>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }
}
