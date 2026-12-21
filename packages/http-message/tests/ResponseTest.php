<?php

declare(strict_types=1);

namespace Renesans\Http\Message\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Renesans\Http\Message\ReasonPhrases;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\Stream;

final class ResponseTest extends TestCase
{
    #[Test]
    public function implementsPsrInterface(): void
    {
        self::assertInstanceOf(ResponseInterface::class, new Response());
    }

    #[Test]
    public function defaults(): void
    {
        $response = new Response();
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('OK', $response->getReasonPhrase());
        self::assertSame('1.1', $response->getProtocolVersion());
        self::assertSame([], $response->getHeaders());
        self::assertInstanceOf(StreamInterface::class, $response->getBody());
        self::assertSame('', (string) $response->getBody());
    }

    #[Test]
    public function customReasonAndHeadersAndBody(): void
    {
        $response = new Response(201, ['Content-Type' => 'text/plain', 'X-A' => ['1', '2']], 'created', '2', 'Made');
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('Made', $response->getReasonPhrase());
        self::assertSame('2', $response->getProtocolVersion());
        self::assertSame('text/plain', $response->getHeaderLine('content-type'));
        self::assertSame('1, 2', $response->getHeaderLine('x-a'));
        self::assertSame('created', (string) $response->getBody());
    }

    #[Test]
    public function reasonPhraseFromMapWhenEmpty(): void
    {
        self::assertSame('Not Found', (new Response(404))->getReasonPhrase());
        self::assertSame('Internal Server Error', (new Response(500))->getReasonPhrase());
        self::assertSame('', (new Response(599))->getReasonPhrase());
        self::assertSame('', (new Response(299, [], null, '1.1', ''))->getReasonPhrase());
    }

    #[Test]
    public function withStatusUpdatesAndIsImmutable(): void
    {
        $response = new Response(200);
        $updated = $response->withStatus(404);
        self::assertSame(404, $updated->getStatusCode());
        self::assertSame('Not Found', $updated->getReasonPhrase());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('OK', $response->getReasonPhrase());

        $custom = $response->withStatus(404, 'Missing');
        self::assertSame('Missing', $custom->getReasonPhrase());

        self::assertSame('200 OK', $response->withStatus(200)->getStatusCode() . ' ' . $response->withStatus(200)->getReasonPhrase());
        self::assertSame($response, $response->withStatus(200));
        self::assertSame($custom, $custom->withStatus(404, 'Missing'));
    }

    #[Test]
    public function rejectsControlCharactersInReasonPhrase(): void
    {
        foreach (["Bad\r\nInjected: 1", "Bad\n", "Bad\r", "Bad\x00", "Bad\t"] as $reason) {
            try {
                new Response(200, [], null, '1.1', $reason);
                self::fail('Expected constructor rejection for reason with control characters');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }

            try {
                (new Response())->withStatus(200, $reason);
                self::fail('Expected withStatus rejection for reason with control characters');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function withStatusUnknownCodeHasEmptyReason(): void
    {
        self::assertSame('', (new Response())->withStatus(499)->getReasonPhrase());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function invalidStatusProvider(): iterable
    {
        yield 'zero' => [0];
        yield 'below range' => [99];
        yield 'above range' => [600];
        yield 'negative' => [-1];
        yield 'large' => [1000];
    }

    #[Test]
    #[DataProvider('invalidStatusProvider')]
    public function invalidStatusInConstructorThrows(int $code): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Response($code);
    }

    #[Test]
    #[DataProvider('invalidStatusProvider')]
    public function invalidStatusInWithStatusThrows(int $code): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Response())->withStatus($code);
    }

    #[Test]
    public function headersAndBodyOperations(): void
    {
        $response = new Response(200, ['X-Test' => 'one']);
        $with = $response->withHeader('x-test', ['two', 'three']);
        self::assertSame(['two', 'three'], $with->getHeader('X-Test'));
        self::assertSame(['one'], $response->getHeader('X-Test'));

        $added = $with->withAddedHeader('X-Test', 'four');
        self::assertSame('two, three, four', $added->getHeaderLine('X-Test'));

        $removed = $added->withoutHeader('x-test');
        self::assertFalse($removed->hasHeader('X-Test'));

        $stream = new Stream('body');
        $withBody = $response->withBody($stream);
        self::assertSame($stream, $withBody->getBody());
        self::assertSame('', (string) $response->getBody());
        self::assertSame($withBody, $withBody->withBody($stream));
    }

    #[Test]
    public function protocolVersionImmutable(): void
    {
        $response = new Response();
        $http2 = $response->withProtocolVersion('2.0');
        self::assertSame('2.0', $http2->getProtocolVersion());
        self::assertSame('1.1', $response->getProtocolVersion());
        self::assertSame($http2, $http2->withProtocolVersion('2.0'));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function phrasesProvider(): iterable
    {
        yield '200' => [200, 'OK'];
        yield '201' => [201, 'Created'];
        yield '204' => [204, 'No Content'];
        yield '301' => [301, 'Moved Permanently'];
        yield '400' => [400, 'Bad Request'];
        yield '403' => [403, 'Forbidden'];
        yield '404' => [404, 'Not Found'];
        yield '418' => [418, "I'm a teapot"];
        yield '500' => [500, 'Internal Server Error'];
        yield '503' => [503, 'Service Unavailable'];
        yield 'unknown' => [499, ''];
    }

    #[Test]
    #[DataProvider('phrasesProvider')]
    public function reasonPhrasesMap(int $code, string $expected): void
    {
        self::assertSame($expected, ReasonPhrases::get($code));
        self::assertSame($expected, (new Response($code))->getReasonPhrase());
    }
}
