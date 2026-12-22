<?php

declare(strict_types=1);

namespace Renesans\Csrf\Tests;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Csrf\CsrfOptions;
use Renesans\Http\Message\ServerRequest;

final class CsrfOptionsTest extends TestCase
{
    #[Test]
    public function itHasSecureDefaults(): void
    {
        $options = new CsrfOptions();

        self::assertSame('X-CSRF-Token', $options->headerName);
        self::assertSame('_token', $options->fieldName);
        self::assertSame(['POST', 'PUT', 'PATCH', 'DELETE'], $options->protectedMethods);
        self::assertSame([], $options->exceptPaths);
        self::assertNull($options->skipWhen);
        self::assertFalse($options->acceptJsonToken);
        self::assertSame(403, $options->failureStatusCode);
        self::assertSame('Invalid CSRF token', $options->failureMessage);
    }

    #[Test]
    public function itSupportsSkipWhenAndCustomValues(): void
    {
        $skip = static fn (ServerRequestInterface $request): bool => $request->getUri()->getPath() === '/internal';
        $options = new CsrfOptions(
            headerName: 'X-XSRF-TOKEN',
            fieldName: 'csrf',
            protectedMethods: ['POST'],
            exceptPaths: ['/webhook', '/api/*'],
            skipWhen: $skip,
            acceptJsonToken: true,
            failureStatusCode: 400,
            failureMessage: 'Bad token',
        );

        self::assertSame('X-XSRF-TOKEN', $options->headerName);
        self::assertSame(['POST'], $options->protectedMethods);
        self::assertSame($skip, $options->skipWhen);
        self::assertTrue($options->acceptJsonToken);
        self::assertSame(400, $options->failureStatusCode);
    }

    #[Test]
    public function itRejectsInvalidOptions(): void
    {
        $cases = [
            static fn (): CsrfOptions => new CsrfOptions(headerName: 'Bad Header'),
            static fn (): CsrfOptions => new CsrfOptions(headerName: ''),
            static fn (): CsrfOptions => new CsrfOptions(fieldName: ''),
            static fn (): CsrfOptions => new CsrfOptions(protectedMethods: []),
            static fn (): CsrfOptions => new CsrfOptions(protectedMethods: ['post']),
            static fn (): CsrfOptions => new CsrfOptions(protectedMethods: ['POST', 'POST']),
            static fn (): CsrfOptions => new CsrfOptions(exceptPaths: ['webhook']),
            static fn (): CsrfOptions => new CsrfOptions(exceptPaths: ['']),
            static fn (): CsrfOptions => new CsrfOptions(failureStatusCode: 200),
            static fn (): CsrfOptions => new CsrfOptions(failureStatusCode: 600),
            static fn (): CsrfOptions => new CsrfOptions(failureMessage: ''),
        ];

        foreach ($cases as $factory) {
            try {
                $factory();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function itAllowsWildcardExceptPattern(): void
    {
        $options = new CsrfOptions(exceptPaths: ['*', '/']);

        self::assertSame(['*', '/'], $options->exceptPaths);
    }
}
