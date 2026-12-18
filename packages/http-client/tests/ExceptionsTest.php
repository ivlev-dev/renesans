<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Client\RequestExceptionInterface;
use Renesans\Http\Client\Exception\HttpClientException;
use Renesans\Http\Client\Exception\NetworkException;
use Renesans\Http\Client\Exception\RequestException;
use Renesans\Http\Client\Exception\TimeoutException;
use Renesans\Http\Client\Exception\TooManyRedirectsException;
use Renesans\Http\Message\Request;

final class ExceptionsTest extends TestCase
{
    #[Test]
    public function httpClientExceptionImplementsPsrClientException(): void
    {
        $exception = new HttpClientException('failure');

        self::assertInstanceOf(ClientExceptionInterface::class, $exception);
        self::assertInstanceOf(\RuntimeException::class, $exception);
        self::assertSame('failure', $exception->getMessage());
    }

    #[Test]
    public function networkExceptionKeepsRequest(): void
    {
        $request = new Request('GET', 'http://example.com/');
        $previous = new \RuntimeException('root');
        $exception = new NetworkException('network down', $request, $previous);

        self::assertInstanceOf(HttpClientException::class, $exception);
        self::assertInstanceOf(NetworkExceptionInterface::class, $exception);
        self::assertSame($request, $exception->getRequest());
        self::assertSame($previous, $exception->getPrevious());
    }

    #[Test]
    public function requestExceptionKeepsRequest(): void
    {
        $request = new Request('GET', 'http://example.com/');
        $exception = new RequestException('bad request', $request);

        self::assertInstanceOf(HttpClientException::class, $exception);
        self::assertInstanceOf(RequestExceptionInterface::class, $exception);
        self::assertSame($request, $exception->getRequest());
    }

    #[Test]
    public function timeoutExceptionIsNetworkException(): void
    {
        $request = new Request('GET', 'http://example.com/');
        $exception = new TimeoutException('timed out', $request);

        self::assertInstanceOf(NetworkException::class, $exception);
        self::assertInstanceOf(NetworkExceptionInterface::class, $exception);
        self::assertSame($request, $exception->getRequest());
    }

    #[Test]
    public function tooManyRedirectsExceptionIsHttpClientException(): void
    {
        $exception = new TooManyRedirectsException('too many');

        self::assertInstanceOf(HttpClientException::class, $exception);
        self::assertInstanceOf(ClientExceptionInterface::class, $exception);
    }
}
