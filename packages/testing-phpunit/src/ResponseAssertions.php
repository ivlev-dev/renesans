<?php

declare(strict_types=1);

namespace Renesans\Testing\PhpUnit;

use PHPUnit\Framework\Assert;
use Renesans\Testing\TestResponse;

final class ResponseAssertions
{
    private function __construct()
    {
    }

    public static function assertStatus(TestResponse $response, int $expected, string $message = ''): void
    {
        $actual = $response->status();

        if ($actual === $expected) {
            Assert::assertSame($expected, $actual);

            return;
        }

        Assert::assertSame($expected, $actual, self::responseMessage($message, $response));
    }

    public static function assertOk(TestResponse $response, string $message = ''): void
    {
        self::assertStatus($response, 200, $message);
    }

    public static function assertCreated(TestResponse $response, string $message = ''): void
    {
        self::assertStatus($response, 201, $message);
    }

    public static function assertNoContent(TestResponse $response, string $message = ''): void
    {
        self::assertStatus($response, 204, $message);
    }

    public static function assertRedirect(TestResponse $response, ?string $location = null, string $message = ''): void
    {
        $isRedirect = $response->isRedirect();
        Assert::assertTrue(
            $isRedirect,
            $isRedirect ? '' : self::responseMessage($message !== '' ? $message : 'Expected redirect response', $response),
        );

        if ($location !== null) {
            self::assertHeader($response, 'Location', $location, $message);
        }
    }

    public static function assertHeader(TestResponse $response, string $name, ?string $expected = null, string $message = ''): void
    {
        $hasHeader = $response->hasHeader($name);
        Assert::assertTrue(
            $hasHeader,
            $hasHeader ? '' : self::responseMessage($message !== '' ? $message : 'Missing header ' . $name, $response),
        );

        if ($expected !== null) {
            $actual = $response->headerLine($name);

            if ($actual === $expected) {
                Assert::assertSame($expected, $actual);
            } else {
                Assert::assertSame($expected, $actual, self::responseMessage($message, $response));
            }
        }
    }

    public static function assertHeaderMissing(TestResponse $response, string $name, string $message = ''): void
    {
        $hasHeader = $response->hasHeader($name);
        Assert::assertFalse(
            $hasHeader,
            $hasHeader ? self::responseMessage($message !== '' ? $message : 'Unexpected header ' . $name, $response) : '',
        );
    }

    public static function assertSee(TestResponse $response, string $needle, string $message = ''): void
    {
        $body = $response->body();
        $contains = str_contains($body, $needle);
        Assert::assertStringContainsString(
            $needle,
            $body,
            $contains ? '' : self::responseMessage($message, $response),
        );
    }

    public static function assertDontSee(TestResponse $response, string $needle, string $message = ''): void
    {
        $body = $response->body();
        $contains = str_contains($body, $needle);
        Assert::assertStringNotContainsString(
            $needle,
            $body,
            $contains ? self::responseMessage($message, $response) : '',
        );
    }

    public static function assertJsonPath(TestResponse $response, string $path, mixed $expected, string $message = ''): void
    {
        $actual = $response->json($path);

        if ($actual === $expected) {
            Assert::assertSame($expected, $actual);

            return;
        }

        Assert::assertSame($expected, $actual, self::responseMessage($message, $response));
    }

    private static function responseMessage(string $message, TestResponse $response): string
    {
        $prefix = $message === '' ? '' : $message . '. ';

        return sprintf(
            '%sHTTP %d, body: %s',
            $prefix,
            $response->status(),
            $response->body(),
        );
    }
}
