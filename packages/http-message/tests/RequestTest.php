<?php

declare(strict_types=1);

namespace Renesans\Http\Message\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Stream;
use Renesans\Http\Message\Uri;

final class RequestTest extends TestCase
{
    #[Test]
    public function implementsPsrInterface(): void
    {
        self::assertInstanceOf(RequestInterface::class, new Request('GET', 'http://example.com/'));
    }

    #[Test]
    public function basicAccessors(): void
    {
        $request = new Request('POST', 'https://example.com/path?x=1');
        self::assertSame('POST', $request->getMethod());
        self::assertInstanceOf(UriInterface::class, $request->getUri());
        self::assertSame('/path?x=1', $request->getRequestTarget());
        self::assertSame('1.1', $request->getProtocolVersion());
        self::assertInstanceOf(StreamInterface::class, $request->getBody());
        self::assertSame('', (string) $request->getBody());
        self::assertSame('example.com', $request->getHeaderLine('Host'));
        self::assertSame('', $request->getHeaderLine('X-Absent'));
        self::assertFalse($request->hasHeader('X-Absent'));
        self::assertSame([], $request->getHeader('X-Absent'));
        self::assertSame(['Host' => ['example.com']], $request->getHeaders());
    }

    #[Test]
    public function uriObjectIsAccepted(): void
    {
        $uri = new Uri('http://example.com/a');
        $request = new Request('GET', $uri);
        self::assertSame($uri, $request->getUri());
    }

    #[Test]
    public function defaultRequestTarget(): void
    {
        self::assertSame('/', (new Request('GET', ''))->getRequestTarget());
        self::assertSame('/', (new Request('GET', 'http://example.com'))->getRequestTarget());
        self::assertSame('/?a=1', (new Request('GET', 'http://example.com/?a=1'))->getRequestTarget());

        $custom = (new Request('OPTIONS', 'http://example.com/'))->withRequestTarget('*');
        self::assertSame('*', $custom->getRequestTarget());
        self::assertSame('/', (new Request('OPTIONS', 'http://example.com/'))->getRequestTarget());
    }

    #[Test]
    public function hostDerivedFromUri(): void
    {
        $request = new Request('GET', 'http://example.com:8080/path');
        self::assertTrue($request->hasHeader('Host'));
        self::assertTrue($request->hasHeader('host'));
        self::assertSame(['example.com:8080'], $request->getHeader('Host'));
        self::assertSame('example.com:8080', $request->getHeaderLine('HOST'));
        self::assertArrayHasKey('Host', $request->getHeaders());

        $https = new Request('GET', 'https://example.com:443/');
        self::assertSame(['example.com'], $https->getHeader('Host'));

        $ipv6 = new Request('GET', 'http://[::1]:8080/');
        self::assertSame('[::1]:8080', $ipv6->getHeaderLine('Host'));
    }

    #[Test]
    public function explicitHostHeaderTakesPrecedence(): void
    {
        $request = new Request('GET', 'http://example.com/', ['Host' => 'override.test']);
        self::assertSame(['override.test'], $request->getHeader('Host'));
        self::assertSame('override.test', $request->getHeaderLine('host'));
    }

    #[Test]
    public function withoutHostHeaderReturnsToDerived(): void
    {
        $request = (new Request('GET', 'http://example.com/', ['Host' => 'override.test']))
            ->withoutHeader('Host');
        self::assertSame('example.com', $request->getHeaderLine('Host'));
    }

    #[Test]
    public function withUriUpdatesDerivedHostAndPreservesExplicit(): void
    {
        $request = new Request('GET', 'http://first.example/');
        $other = new Uri('http://second.example:9000/path');

        $updated = $request->withUri($other);
        self::assertSame('second.example:9000', $updated->getHeaderLine('Host'));
        self::assertSame('first.example', $request->getHeaderLine('Host'));
        self::assertSame($other, $updated->getUri());

        $preserved = $request->withUri($other, true);
        self::assertSame('second.example:9000', $preserved->getHeaderLine('Host'));

        $explicit = new Request('GET', 'http://first.example/', ['Host' => 'explicit.example']);
        $preservedExplicit = $explicit->withUri($other, true);
        self::assertSame('explicit.example', $preservedExplicit->getHeaderLine('Host'));
        $replacedExplicit = $explicit->withUri($other, false);
        self::assertSame('second.example:9000', $replacedExplicit->getHeaderLine('Host'));
        self::assertTrue($explicit->hasHeader('Host'));
        self::assertSame('explicit.example', $explicit->getHeaderLine('Host'));

        self::assertSame($request, $request->withUri($request->getUri()));
    }

    #[Test]
    public function withUriWithoutHostPreservesExistingHost(): void
    {
        $explicit = new Request('GET', 'http://origin.example/', ['Host' => 'orig.example']);
        $relative = $explicit->withUri(new Uri('/relative'));

        self::assertSame('orig.example', $relative->getHeaderLine('Host'));
        self::assertSame('/relative', $relative->getUri()->getPath());

        $derived = new Request('GET', 'http://origin.example/old');
        $derivedRelative = $derived->withUri(new Uri('/relative'));

        self::assertSame('origin.example', $derivedRelative->getHeaderLine('Host'));
        self::assertSame('origin.example', $derived->getHeaderLine('Host'));
    }

    #[Test]
    public function headerValuesRejectControlCharactersExceptTab(): void
    {
        foreach (["bad\0value", "bad\x01value", "bad\x1Fvalue", "bad\x7Fvalue", "bad\r\nvalue"] as $value) {
            try {
                new Request('GET', '/', ['X-Bad' => $value]);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $request = new Request('GET', '/', ['X-Tab' => "a\tb"]);
        self::assertSame(["a\tb"], $request->getHeader('X-Tab'));
    }

    #[Test]
    public function relativeUriHasNoHost(): void
    {
        $request = new Request('GET', '/relative/path?x=1');
        self::assertFalse($request->hasHeader('Host'));
        self::assertSame('', $request->getHeaderLine('Host'));
        self::assertSame([], $request->getHeader('Host'));
        self::assertArrayNotHasKey('Host', $request->getHeaders());
        self::assertSame('/relative/path?x=1', $request->getRequestTarget());
    }

    #[Test]
    public function headersAreCaseInsensitiveAndImmutable(): void
    {
        $request = new Request('GET', 'http://example.com/', [
            'Content-Type' => 'application/json',
            'X-Multi' => ['a', 'b'],
        ]);

        self::assertSame(['application/json'], $request->getHeader('content-type'));
        self::assertSame('application/json', $request->getHeaderLine('CONTENT-TYPE'));
        self::assertSame(['a', 'b'], $request->getHeader('x-multi'));
        self::assertSame('a, b', $request->getHeaderLine('X-Multi'));

        $with = $request->withHeader('X-Custom', ['v1', 'v2']);
        self::assertSame(['v1', 'v2'], $with->getHeader('x-custom'));
        self::assertFalse($request->hasHeader('X-Custom'));
        self::assertArrayHasKey('X-Custom', $with->getHeaders());

        $added = $with->withAddedHeader('x-custom', 'v3');
        self::assertSame(['v1', 'v2', 'v3'], $added->getHeader('X-Custom'));
        self::assertSame('v1, v2, v3', $added->getHeaderLine('X-Custom'));
        self::assertSame(['v1', 'v2'], $with->getHeader('X-Custom'));

        $addedArray = $with->withAddedHeader('X-Empty', ['a', 'b']);
        self::assertSame(['a', 'b'], $addedArray->getHeader('X-Empty'));

        $removed = $added->withoutHeader('X-CUSTOM');
        self::assertFalse($removed->hasHeader('x-custom'));
        self::assertTrue($added->hasHeader('x-custom'));
        self::assertSame($removed, $removed->withoutHeader('x-custom'));
    }

    #[Test]
    public function withHeaderReplacesExistingCaseInsensitively(): void
    {
        $request = new Request('GET', '/', ['X-Test' => 'one']);
        $replaced = $request->withHeader('x-test', 'two');
        self::assertSame(['two'], $replaced->getHeader('X-Test'));
        self::assertSame(['x-test' => ['two']], array_intersect_key($replaced->getHeaders(), ['x-test' => true]));
        self::assertSame(['X-Test' => ['one']], array_intersect_key($request->getHeaders(), ['X-Test' => true]));
    }

    #[Test]
    public function withHeaderSameValueReturnsSameInstance(): void
    {
        $request = new Request('GET', '/', ['X-Test' => ['a', 'b']]);
        self::assertSame($request, $request->withHeader('x-test', ['a', 'b']));
    }

    #[Test]
    public function headerValuesAreTrimmed(): void
    {
        $request = new Request('GET', '/', ['X-Pad' => '  value  ']);
        self::assertSame(['value'], $request->getHeader('X-Pad'));
        self::assertSame(['b'], $request->withHeader('X-A', ['  b '])->getHeader('X-A'));
        self::assertSame('a, b', $request->withHeader('X-Comma', 'a, b')->getHeaderLine('X-Comma'));
    }

    #[Test]
    public function invalidHeaderNameThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Request('GET', '/', ['Bad Name' => 'v']);
    }

    #[Test]
    public function emptyHeaderNameThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Request('GET', '/'))->withHeader('', 'v');
    }

    #[Test]
    public function headerValueWithNewlineThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Request('GET', '/'))->withHeader('X-Bad', "a\r\nb");
    }

    #[Test]
    public function invalidHeaderValueTypeThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->requestWithHeaderValue(new \stdClass());
    }

    #[Test]
    public function headerValueArrayWithInvalidElementThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->requestWithHeaderValue(['ok', new \stdClass()]);
    }

    #[Test]
    public function bodyFromStringResourceAndStream(): void
    {
        $fromString = new Request('POST', '/', [], 'hello');
        self::assertSame('hello', (string) $fromString->getBody());

        $resource = fopen('php://temp', 'r+b');
        self::assertNotFalse($resource);
        fwrite($resource, 'resource-body');
        rewind($resource);
        $fromResource = new Request('POST', '/', [], $resource);
        self::assertSame('resource-body', $fromResource->getBody()->getContents());

        $stream = new Stream('stream-body');
        $fromStream = new Request('POST', '/', [], $stream);
        self::assertSame($stream, $fromStream->getBody());
    }

    #[Test]
    public function invalidBodyThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Request('POST', '/', [], 123);
    }

    #[Test]
    public function withBodyIsImmutable(): void
    {
        $request = new Request('POST', '/', [], 'first');
        $stream = new Stream('second');
        $updated = $request->withBody($stream);
        self::assertSame($stream, $updated->getBody());
        self::assertSame('first', (string) $request->getBody());
        self::assertSame($updated, $updated->withBody($stream));
    }

    #[Test]
    public function methodPreservesCaseAndIsImmutable(): void
    {
        $request = new Request('get', '/');
        self::assertSame('get', $request->getMethod());
        $upper = $request->withMethod('GET');
        self::assertSame('GET', $upper->getMethod());
        self::assertSame('get', $request->getMethod());
        self::assertSame($upper, $upper->withMethod('GET'));
    }

    #[Test]
    public function protocolVersionHandling(): void
    {
        $request = new Request('GET', '/', [], null, '2');
        self::assertSame('2', $request->getProtocolVersion());
        $updated = $request->withProtocolVersion('1.0');
        self::assertSame('1.0', $updated->getProtocolVersion());
        self::assertSame('2', $request->getProtocolVersion());
        self::assertSame($updated, $updated->withProtocolVersion('1.0'));

        $emptyVersion = new Request('GET', '/', [], null, '');
        self::assertSame('1.1', $emptyVersion->getProtocolVersion());
        self::assertSame('1.1', $request->withProtocolVersion('')->getProtocolVersion());
    }

    #[Test]
    public function withRequestTargetSameValueReturnsSameInstance(): void
    {
        $request = (new Request('GET', '/'))->withRequestTarget('/custom');
        self::assertSame($request, $request->withRequestTarget('/custom'));
    }

    #[Test]
    public function emptyRequestTargetThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Request('GET', '/'))->withRequestTarget('');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function methodProvider(): iterable
    {
        yield 'GET' => ['GET'];
        yield 'POST' => ['POST'];
        yield 'PUT' => ['PUT'];
        yield 'DELETE' => ['DELETE'];
        yield 'PATCH' => ['PATCH'];
        yield 'OPTIONS' => ['OPTIONS'];
        yield 'HEAD' => ['HEAD'];
        yield 'custom' => ['CUSTOM-METHOD'];
    }

    #[Test]
    #[DataProvider('methodProvider')]
    public function acceptsMethods(string $method): void
    {
        self::assertSame($method, new Request($method, '/')->getMethod());
    }

    #[Test]
    public function headerNameCacheSaturationKeepsValidationAndCaseInsensitivity(): void
    {
        $request = new Request('GET', '/');

        for ($i = 0; $i < 600; $i++) {
            $request = $request->withHeader('X-Bulk-' . $i, 'v' . $i);
        }

        $this->assertSame('v599', $request->getHeaderLine('x-bulk-599'));
        $this->assertSame($request, $request->withHeader('X-BULK-599', 'v599'));

        $this->expectException(InvalidArgumentException::class);
        $request->withHeader('Bad Name', 'v');
    }

    private function requestWithHeaderValue(mixed $value): Request
    {
        return (new Request('GET', '/'))->withHeader('X-Bad', $value);
    }
}
