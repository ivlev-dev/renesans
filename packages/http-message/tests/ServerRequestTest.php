<?php

declare(strict_types=1);

namespace Renesans\Http\Message\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Stream;
use Renesans\Http\Message\UploadedFile;
use Renesans\Http\Message\Uri;

final class ServerRequestTest extends TestCase
{
    #[Test]
    public function implementsPsrInterface(): void
    {
        self::assertInstanceOf(ServerRequestInterface::class, new ServerRequest('GET', '/'));
    }

    #[Test]
    public function defaults(): void
    {
        $request = new ServerRequest('GET', 'http://example.com/path?x=1');
        self::assertSame([], $request->getServerParams());
        self::assertSame([], $request->getCookieParams());
        self::assertSame([], $request->getUploadedFiles());
        self::assertNull($request->getParsedBody());
        self::assertSame([], $request->getAttributes());
    }

    #[Test]
    public function serverParamsAreReturned(): void
    {
        $params = ['REQUEST_METHOD' => 'GET', 'SERVER_PORT' => '80'];
        $request = new ServerRequest('GET', '/', [], null, '1.1', $params);
        self::assertSame($params, $request->getServerParams());
    }

    #[Test]
    public function queryParamsLazyParsedFromUri(): void
    {
        $request = new ServerRequest('GET', '/search?q=hello+world&tags[]=a&tags[]=b&empty=');
        self::assertSame(['q' => 'hello world', 'tags' => ['a', 'b'], 'empty' => ''], $request->getQueryParams());

        $empty = new ServerRequest('GET', '/search');
        self::assertSame([], $empty->getQueryParams());
    }

    #[Test]
    public function withQueryParamsOverridesUriQueryAndIsImmutable(): void
    {
        $request = new ServerRequest('GET', '/search?q=old');
        $updated = $request->withQueryParams(['q' => 'new']);
        self::assertSame(['q' => 'new'], $updated->getQueryParams());
        self::assertSame(['q' => 'old'], $request->getQueryParams());
        self::assertSame($updated, $updated->withQueryParams(['q' => 'new']));
    }

    #[Test]
    public function withUriResetsDerivedQueryParamsButKeepsExplicit(): void
    {
        $request = new ServerRequest('GET', '/search?a=1');
        self::assertSame(['a' => '1'], $request->getQueryParams());

        $moved = $request->withUri(new Uri('/search?b=2'));
        self::assertSame(['b' => '2'], $moved->getQueryParams());

        $explicit = $request->withQueryParams(['custom' => 'yes'])->withUri(new Uri('/search?b=2'));
        self::assertSame(['custom' => 'yes'], $explicit->getQueryParams());
    }

    #[Test]
    public function cookieParamsAreImmutable(): void
    {
        $request = new ServerRequest('GET', '/');
        $with = $request->withCookieParams(['session' => 'abc']);
        self::assertSame(['session' => 'abc'], $with->getCookieParams());
        self::assertSame([], $request->getCookieParams());
        self::assertSame($with, $with->withCookieParams(['session' => 'abc']));
    }

    #[Test]
    public function uploadedFilesArrayAndNestedArrays(): void
    {
        $file = new UploadedFile(new Stream('data'), 4, UPLOAD_ERR_OK, 'a.txt', 'text/plain');
        $nested = ['avatar' => $file, 'docs' => ['first' => $file]];

        $request = new ServerRequest('POST', '/');
        $with = $request->withUploadedFiles($nested);
        self::assertSame($nested, $with->getUploadedFiles());
        self::assertSame([], $request->getUploadedFiles());
        self::assertSame($with, $with->withUploadedFiles($nested));
    }

    #[Test]
    public function uploadedFilesRejectInvalidValues(): void
    {
        $request = new ServerRequest('POST', '/');
        $this->expectException(InvalidArgumentException::class);
        $request->withUploadedFiles(['bad' => 'not-a-file']);
    }

    #[Test]
    public function parsedBodyArrayObjectAndNull(): void
    {
        $request = new ServerRequest('POST', '/');
        $arrayBody = $request->withParsedBody(['a' => 1]);
        self::assertSame(['a' => 1], $arrayBody->getParsedBody());
        self::assertNull($request->getParsedBody());
        self::assertSame($arrayBody, $arrayBody->withParsedBody(['a' => 1]));

        $object = new \stdClass();
        $object->x = 1;
        self::assertSame($object, $arrayBody->withParsedBody($object)->getParsedBody());

        $cleared = $arrayBody->withParsedBody(null);
        self::assertNull($cleared->getParsedBody());
        self::assertSame(['a' => 1], $arrayBody->getParsedBody());
    }

    #[Test]
    public function parsedBodyRejectsScalar(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ServerRequest('POST', '/'))->withParsedBody('string');
    }

    #[Test]
    public function attributesOperations(): void
    {
        $request = new ServerRequest('GET', '/');
        $with = $request->withAttribute('user', ['id' => 1])->withAttribute('null-value', null);

        self::assertSame(['id' => 1], $with->getAttribute('user'));
        self::assertNull($with->getAttribute('null-value', 'fallback'));
        self::assertSame('fallback', $with->getAttribute('missing', 'fallback'));
        self::assertNull($with->getAttribute('missing'));
        self::assertSame(['user' => ['id' => 1], 'null-value' => null], $with->getAttributes());
        self::assertSame([], $request->getAttributes());
        self::assertSame($with, $with->withAttribute('user', ['id' => 1]));

        $without = $with->withoutAttribute('user');
        self::assertNull($without->getAttribute('user'));
        self::assertArrayNotHasKey('user', $without->getAttributes());
        self::assertSame(['user' => ['id' => 1], 'null-value' => null], $with->getAttributes());
        self::assertSame($without, $without->withoutAttribute('user'));
    }

    #[Test]
    public function invalidAttributeNameThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ServerRequest('GET', '/'))->withAttribute(123, 'value');
    }

    #[Test]
    public function withMethodsPreserveAllServerRequestData(): void
    {
        $file = new UploadedFile(new Stream('data'), 4, UPLOAD_ERR_OK, 'a.txt', 'text/plain');
        $parsed = new \stdClass();
        $serverParams = ['REMOTE_ADDR' => '127.0.0.1'];
        $cookies = ['sid' => '1'];
        $query = ['q' => 'x'];
        $uploads = ['file' => $file];
        $parsedBody = ['field' => 'value'];
        $attributes = ['route' => '/home'];

        $request = new ServerRequest('GET', 'http://example.com/path', ['X-Test' => 'v'], 'body', '2', $serverParams);
        $request = $request
            ->withCookieParams($cookies)
            ->withQueryParams($query)
            ->withUploadedFiles($uploads)
            ->withParsedBody($parsedBody)
            ->withAttribute('route', '/home');

        $clone = $request
            ->withMethod('POST')
            ->withUri(new Uri('http://other.example/new'), false)
            ->withHeader('X-New', 'yes')
            ->withAddedHeader('X-Test', 'v2')
            ->withoutHeader('X-New')
            ->withBody(new Stream('new-body'))
            ->withProtocolVersion('1.0')
            ->withRequestTarget('/custom');

        self::assertSame($serverParams, $clone->getServerParams());
        self::assertSame($cookies, $clone->getCookieParams());
        self::assertSame($query, $clone->getQueryParams());
        self::assertSame($uploads, $clone->getUploadedFiles());
        self::assertSame($parsedBody, $clone->getParsedBody());
        self::assertSame($attributes, $clone->getAttributes());
        self::assertSame('POST', $clone->getMethod());
        self::assertSame('other.example', $clone->getHeaderLine('Host'));
        self::assertSame(['v', 'v2'], $clone->getHeader('X-Test'));
        self::assertFalse($clone->hasHeader('X-New'));
        self::assertSame('new-body', (string) $clone->getBody());
        self::assertSame('1.0', $clone->getProtocolVersion());
        self::assertSame('/custom', $clone->getRequestTarget());
        self::assertSame('route', array_key_first($clone->getAttributes()));

        self::assertSame('GET', $request->getMethod());
        self::assertSame('2', $request->getProtocolVersion());
        self::assertSame('body', (string) $request->getBody());
    }

    #[Test]
    public function withCookieParamsPreservesAttributes(): void
    {
        $request = (new ServerRequest('GET', '/'))->withAttribute('k', 'v');
        $withCookie = $request->withCookieParams(['a' => 'b']);
        self::assertSame(['k' => 'v'], $withCookie->getAttributes());
        self::assertSame(['a' => 'b'], $withCookie->getCookieParams());
    }

    #[Test]
    public function uploadedFileInstanceIsAccepted(): void
    {
        $file = new UploadedFile(new Stream('x'), 1, UPLOAD_ERR_OK);
        $request = (new ServerRequest('POST', '/'))->withUploadedFiles([$file]);
        $files = $request->getUploadedFiles();
        self::assertInstanceOf(UploadedFileInterface::class, $files[0]);
    }
}
