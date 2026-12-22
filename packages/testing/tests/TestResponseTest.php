<?php

declare(strict_types=1);

namespace Renesans\Testing\Tests;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\Stream;
use Renesans\Testing\PhpUnit\ResponseAssertions;
use Renesans\Testing\TestResponse;
use RuntimeException;

final class TestResponseTest extends TestCase
{
    #[Test]
    public function itExposesStatusHeadersBodyAndCookies(): void
    {
        $response = new Response(
            201,
            [
                'Content-Type' => 'application/json',
                'X-Multi' => ['one', 'two'],
                'Set-Cookie' => [
                    'first=one; Path=/; HttpOnly',
                    'second=two%20words; Path=/app; Max-Age=60',
                ],
            ],
            '{"id":42,"nested":{"name":"Alice"},"tags":["a","b"]}',
        );
        $testResponse = new TestResponse($response);

        self::assertSame(201, $testResponse->status());
        self::assertSame(201, $testResponse->statusCode());
        self::assertSame(201, $testResponse->getStatusCode());
        self::assertTrue($testResponse->isSuccessful());
        self::assertFalse($testResponse->isOk());
        self::assertTrue($testResponse->isCreated());
        self::assertFalse($testResponse->isNoContent());
        self::assertFalse($testResponse->isRedirect());
        self::assertFalse($testResponse->isClientError());
        self::assertFalse($testResponse->isServerError());
        self::assertSame($response, $testResponse->getResponse());

        self::assertTrue($testResponse->hasHeader('content-type'));
        self::assertSame('application/json', $testResponse->header('Content-Type'));
        self::assertSame('application/json', $testResponse->headerLine('CONTENT-TYPE'));
        self::assertSame(['one', 'two'], $testResponse->headerValues('X-Multi'));
        self::assertSame('one, two', $testResponse->headerLine('X-Multi'));
        self::assertNull($testResponse->header('Missing'));
        self::assertArrayHasKey('x-multi', $testResponse->headers());

        self::assertSame($testResponse->body(), $testResponse->text());
        self::assertSame($testResponse->body(), $testResponse->getBody());
        self::assertCount(2, $testResponse->setCookieHeaders());

        $cookies = $testResponse->cookies();
        self::assertCount(2, $cookies);
        self::assertSame('first', $cookies[0]->name);
        self::assertSame('one', $cookies[0]->value);
        self::assertSame('second', $cookies[1]->name);
        self::assertSame('two words', $cookies[1]->value);
        self::assertSame('second', $testResponse->cookie('second')?->name);
        self::assertNull($testResponse->cookie('missing'));
    }

    #[Test]
    public function itClassifiesOtherStatusCodes(): void
    {
        $redirect = new TestResponse(new Response(302, ['Location' => '/login'], ''));
        $clientError = new TestResponse(new Response(404, [], 'missing'));
        $serverError = new TestResponse(new Response(500, [], 'fail'));
        $noContent = new TestResponse(new Response(204));
        $ok = new TestResponse(new Response(200, [], 'ok'));

        self::assertTrue($redirect->isRedirect());
        self::assertTrue($clientError->isClientError());
        self::assertTrue($serverError->isServerError());
        self::assertTrue($noContent->isNoContent());
        self::assertTrue($noContent->isSuccessful());
        self::assertTrue($ok->isOk());
        self::assertSame('1.1', $ok->getResponse()->getProtocolVersion());
    }

    #[Test]
    public function itDecodesJsonAndSupportsDotPathsAndDefaults(): void
    {
        $response = new TestResponse(new Response(
            200,
            ['Content-Type' => 'application/json'],
            '{"id":42,"nested":{"name":"Alice","active":true},"tags":["a","b"],"empty":null}',
        ));

        $decoded = $response->json();
        self::assertIsArray($decoded);
        self::assertSame(42, $decoded['id']);
        self::assertSame(42, $response->json('id'));
        self::assertSame('Alice', $response->json('nested.name'));
        self::assertTrue($response->json('nested.active'));
        self::assertSame('b', $response->json('tags.1'));
        self::assertNull($response->json('empty'));
        self::assertSame('fallback', $response->json('missing.path', 'fallback'));

        $scalar = new TestResponse(new Response(200, [], '"plain"'));
        self::assertSame('plain', $scalar->json());
        self::assertSame(42, $scalar->json('key', 42));

        $list = new TestResponse(new Response(200, [], '[1,2,3]'));
        self::assertSame([1, 2, 3], $list->json());
    }

    #[Test]
    public function itThrowsClearErrorsForEmptyAndInvalidJson(): void
    {
        $empty = new TestResponse(new Response(200, [], ''));
        $invalid = new TestResponse(new Response(200, ['Content-Type' => 'text/html'], '<html>not json</html>'));

        try {
            $empty->json();
            self::fail('Expected RuntimeException');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('empty', $error->getMessage());
        }

        try {
            $invalid->json();
            self::fail('Expected RuntimeException');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('not valid JSON', $error->getMessage());
            self::assertStringContainsString('<html>not json</html>', $error->getMessage());
        }
    }

    #[Test]
    public function itCachesDecodedJsonAndHandlesDotPathEdgeCases(): void
    {
        $response = new TestResponse(new Response(
            200,
            ['Content-Type' => 'application/json'],
            '{"nested":{"list":[{"value":1}],"empty":""},"0":"zero"}',
        ));

        $first = $response->json();
        $second = $response->json();
        self::assertSame($first, $second);
        self::assertSame(1, $response->json('nested.list.0.value'));
        self::assertSame('fallback', $response->json('nested.list.5.value', 'fallback'));
        self::assertSame('fallback', $response->json('nested.empty.value', 'fallback'));
        self::assertSame('fallback', $response->json('', 'fallback'));
        self::assertSame('zero', $response->json('0'));

        $scalar = new TestResponse(new Response(200, [], '42'));
        self::assertSame(42, $scalar->json());
        self::assertSame('default', $scalar->json('any', 'default'));

        $empty = new TestResponse(new Response(200, [], ' '));

        foreach ([1, 2] as $attempt) {
            try {
                $empty->json();
                self::fail('Expected RuntimeException on attempt ' . $attempt);
            } catch (RuntimeException $error) {
                self::assertStringContainsString('empty', $error->getMessage());
            }
        }
    }

    #[Test]
    public function itSnapshotsBodyWithoutBreakingSeekableStream(): void
    {
        $stream = new Stream('payload');
        $response = new Response(200, [], $stream);
        $stream->getContents();
        self::assertSame('', $stream->getContents());

        $testResponse = new TestResponse($response);
        $firstBody = $testResponse->body();
        self::assertSame('payload', $firstBody);
        $secondBody = $testResponse->body();
        self::assertSame($firstBody, $secondBody);

        $stream->rewind();
        self::assertSame('payload', $stream->getContents());
    }

    #[Test]
    public function responseAssertionsProvideHelpfulMessages(): void
    {
        $json = new TestResponse(new Response(
            200,
            ['Content-Type' => 'application/json', 'X-Header' => 'value'],
            '{"status":"ok","count":2}',
        ));

        ResponseAssertions::assertOk($json);
        ResponseAssertions::assertStatus($json, 200);
        ResponseAssertions::assertHeader($json, 'X-Header', 'value');
        ResponseAssertions::assertHeaderMissing($json, 'X-Missing');
        ResponseAssertions::assertSee($json, '"status":"ok"');
        ResponseAssertions::assertDontSee($json, 'error');
        ResponseAssertions::assertJsonPath($json, 'status', 'ok');
        ResponseAssertions::assertJsonPath($json, 'count', 2);

        $redirect = new TestResponse(new Response(302, ['Location' => '/done'], ''));
        ResponseAssertions::assertRedirect($redirect, '/done');
        ResponseAssertions::assertCreated(new TestResponse(new Response(201, [], '')));
        ResponseAssertions::assertNoContent(new TestResponse(new Response(204)));

        try {
            ResponseAssertions::assertStatus($json, 404, 'Unexpected status');
            self::fail('Expected AssertionFailedError');
        } catch (AssertionFailedError $error) {
            self::assertStringContainsString('Unexpected status', $error->getMessage());
            self::assertStringContainsString('{"status":"ok","count":2}', $error->getMessage());
        }

        try {
            ResponseAssertions::assertJsonPath($json, 'status', 'failed');
            self::fail('Expected AssertionFailedError');
        } catch (AssertionFailedError $error) {
            self::assertStringContainsString('HTTP 200', $error->getMessage());
        }

        try {
            ResponseAssertions::assertHeader($json, 'X-Missing');
            self::fail('Expected AssertionFailedError');
        } catch (AssertionFailedError $error) {
            self::assertStringContainsString('Missing header X-Missing', $error->getMessage());
        }

        try {
            ResponseAssertions::assertRedirect($json);
            self::fail('Expected AssertionFailedError');
        } catch (AssertionFailedError $error) {
            self::assertStringContainsString('Expected redirect response', $error->getMessage());
        }
    }
}
