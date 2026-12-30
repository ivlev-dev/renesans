<?php

declare(strict_types=1);

namespace Renesans\Http2\Tests\Connection;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\Connection\HeaderValidator;

final class HeaderValidatorFastPathTest extends TestCase
{
    #[Test]
    public function validatesHeaderNamesWithoutRegexWithSameStrictness(): void
    {
        self::assertTrue(HeaderValidator::isValidName('x-request-id'));
        self::assertTrue(HeaderValidator::isValidName(':method'));
        self::assertTrue(HeaderValidator::isValidName('a!#$%&\'*+-.^_`|~9'));
        self::assertFalse(HeaderValidator::isValidName(''));
        self::assertFalse(HeaderValidator::isValidName(':'));
        self::assertFalse(HeaderValidator::isValidName('::method'));
        self::assertFalse(HeaderValidator::isValidName('X-Upper'));
        self::assertFalse(HeaderValidator::isValidName(':Method'));
        self::assertFalse(HeaderValidator::isValidName("x-\x00bad"));
        self::assertFalse(HeaderValidator::isValidName("x-bad\n"));
        self::assertFalse(HeaderValidator::isValidName('x-bad:name'));
    }

    #[Test]
    public function validatesHeaderValuesWithoutRegex(): void
    {
        self::assertTrue(HeaderValidator::isValidValue(''));
        self::assertTrue(HeaderValidator::isValidValue('abc def'));
        self::assertTrue(HeaderValidator::isValidValue("a\tb"));
        self::assertFalse(HeaderValidator::isValidValue(' leading'));
        self::assertFalse(HeaderValidator::isValidValue('trailing '));
        self::assertFalse(HeaderValidator::isValidValue("\tvalue"));
        self::assertFalse(HeaderValidator::isValidValue("value\t"));
        self::assertFalse(HeaderValidator::isValidValue("a\x00b"));
        self::assertFalse(HeaderValidator::isValidValue("a\x1Fb"));
        self::assertFalse(HeaderValidator::isValidValue("a\x7Fb"));
        self::assertFalse(HeaderValidator::isValidValue("a\nb"));
    }

    #[Test]
    public function validatesResponseStatusAndTeWithoutRegex(): void
    {
        $headers = static fn (string $status): array => [
            [':status', $status],
        ];
        foreach (['100', '200', '304', '404', '503', '599'] as $status) {
            self::assertNull(
                HeaderValidator::validateHeaderList($headers($status), false, true, false),
                'Status ' . $status . ' must be accepted',
            );
        }
        self::assertSame(
            'HTTP/2 forbids 101 Switching Protocols status',
            HeaderValidator::validateHeaderList($headers('101'), false, true, false),
        );
        foreach (['', '20', '2000', '099', '600', '2a0'] as $status) {
            self::assertSame(
                'Missing or invalid :status pseudo-header',
                HeaderValidator::validateHeaderList($headers($status), false, true, false),
            );
        }
        self::assertSame(
            'Invalid header value',
            HeaderValidator::validateHeaderList($headers("20\n"), false, true, false),
        );
        self::assertSame(
            'Invalid header value',
            HeaderValidator::validateHeaderList($headers(' 200'), false, true, false),
        );

        self::assertTrue(HeaderValidator::isValidTeValue('trailers'));
        self::assertTrue(HeaderValidator::isValidTeValue('Trailers'));
        self::assertTrue(HeaderValidator::isValidTeValue(" \tTRAILERS\t"));
        self::assertFalse(HeaderValidator::isValidTeValue('trailers, deflate'));
    }

    #[Test]
    public function preservesPseudoHeaderValidationRules(): void
    {
        self::assertNull(HeaderValidator::validateHeaderList([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':authority', 'example.test:443'],
            [':path', '/'],
        ], true, false, false));

        self::assertSame('Unknown pseudo-header', HeaderValidator::validateHeaderList([
            [':unknown', 'value'],
        ], true, false, false));
        self::assertSame('Invalid header name', HeaderValidator::validateHeaderList([
            [':path', '/'],
            ['X-Upper', 'value'],
        ], true, false, false));
        self::assertSame('Pseudo-header in trailing headers', HeaderValidator::validateHeaderList([
            [':status', '200'],
        ], false, false, true));
        self::assertNull(HeaderValidator::validateHeaderList([
            [':method', 'OPTIONS'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', '*'],
        ], true, false, false));
        self::assertSame('Invalid :path pseudo-header', HeaderValidator::validateHeaderList([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', '*'],
        ], true, false, false));
    }
}
