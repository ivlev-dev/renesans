<?php

declare(strict_types=1);

namespace Renesans\Testing\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UploadedFileInterface;
use Renesans\Http\Message\Stream;
use Renesans\Http\Message\UploadedFile;
use Renesans\Session\Session;
use Renesans\Testing\RequestBuilder;
use Renesans\Testing\TestRequest;
use RuntimeException;

final class RequestBuilderTest extends TestCase
{
    #[Test]
    public function itBuildsGetRequestWithHeadersCookiesQueryAndServerParams(): void
    {
        $request = (new RequestBuilder('get', '/users?existing=1', 'https://api.example.com/base'))
            ->withHeader('Accept', 'application/json')
            ->withAddedHeader('X-Multi', 'one')
            ->withAddedHeader('X-Multi', 'two')
            ->withHeaders(['X-Other' => 'value', 'X-List' => ['a', 'b']])
            ->withCookie('session', 'abc 123')
            ->withCookies(['theme' => 'dark'])
            ->withQuery(['page' => 2])
            ->withQueryParam('per_page', 50)
            ->withRemoteAddr('10.0.0.5')
            ->withServerParam('HTTP_X_CUSTOM', 'yes')
            ->withAttribute('flag', true)
            ->build();

        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://api.example.com/base/users?existing=1&page=2&per_page=50', (string) $request->getUri());
        self::assertSame(['application/json'], $request->getHeader('Accept'));
        self::assertSame(['one', 'two'], $request->getHeader('X-Multi'));
        self::assertSame(['a', 'b'], $request->getHeader('X-List'));
        self::assertSame(['value'], $request->getHeader('X-Other'));
        self::assertSame('2', $request->getQueryParams()['page']);
        self::assertSame('50', $request->getQueryParams()['per_page']);
        self::assertSame('abc 123', $request->getCookieParams()['session']);
        self::assertSame('dark', $request->getCookieParams()['theme']);
        self::assertStringContainsString('session=abc%20123', $request->getHeaderLine('Cookie'));
        self::assertStringContainsString('theme=dark', $request->getHeaderLine('Cookie'));
        self::assertSame('10.0.0.5', $request->getServerParams()['REMOTE_ADDR']);
        self::assertSame('yes', $request->getServerParams()['HTTP_X_CUSTOM']);
        self::assertSame('GET', $request->getServerParams()['REQUEST_METHOD']);
        self::assertSame('/base/users?existing=1&page=2&per_page=50', $request->getServerParams()['REQUEST_URI']);
        self::assertSame('https', $request->getServerParams()['HTTPS'] === 'on' ? 'https' : 'http');
        self::assertTrue($request->getAttribute('flag'));
        self::assertSame([], $request->getUploadedFiles());
    }

    #[Test]
    public function itUsesDefaultRemoteAddrAndAbsoluteUri(): void
    {
        $default = (new RequestBuilder('GET', '/', 'http://localhost'))->build();
        self::assertSame('127.0.0.1', $default->getServerParams()['REMOTE_ADDR']);
        self::assertSame('off', $default->getServerParams()['HTTPS']);
        self::assertSame('http://localhost/', (string) $default->getUri());

        $absolute = (new RequestBuilder('GET', 'https://other.test/path?x=1', 'http://localhost'))->build();
        self::assertSame('https://other.test/path?x=1', (string) $absolute->getUri());

        $empty = (new RequestBuilder('GET', '', 'http://localhost/api'))->build();
        self::assertSame('http://localhost/api/', (string) $empty->getUri());

        $queryOnly = (new RequestBuilder('GET', '?a=1', 'http://localhost'))->build();
        self::assertSame('http://localhost/?a=1', (string) $queryOnly->getUri());
    }

    #[Test]
    public function itBuildsFormRequests(): void
    {
        $request = (new RequestBuilder('POST', '/submit', 'http://localhost'))
            ->withForm(['name' => 'Alice Smith', 'tags' => ['a', 'b']])
            ->build();

        self::assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
        self::assertSame('name=Alice%20Smith&tags%5B0%5D=a&tags%5B1%5D=b', (string) $request->getBody());
        $parsed = $request->getParsedBody();
        self::assertIsArray($parsed);
        self::assertSame('Alice Smith', $parsed['name']);
    }

    #[Test]
    public function itBuildsJsonRequests(): void
    {
        $request = (new RequestBuilder('POST', '/api/users', 'http://localhost'))
            ->withJson(['name' => 'Alice', 'roles' => ['admin'], 'meta' => ['active' => true]])
            ->build();

        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame(
            '{"name":"Alice","roles":["admin"],"meta":{"active":true}}',
            (string) $request->getBody(),
        );
        $parsed = $request->getParsedBody();
        self::assertIsArray($parsed);
        self::assertSame('Alice', $parsed['name']);
        self::assertSame(['admin'], $parsed['roles']);
    }

    #[Test]
    public function itAllowsOverridingJsonContentType(): void
    {
        $request = (new RequestBuilder('POST', '/api/users', 'http://localhost'))
            ->withJson(['ok' => true])
            ->withHeader('Content-Type', 'application/vnd.api+json')
            ->build();

        self::assertSame('application/vnd.api+json', $request->getHeaderLine('Content-Type'));
        self::assertSame('{"ok":true}', (string) $request->getBody());
    }

    #[Test]
    public function itBuildsRawRequests(): void
    {
        $raw = (new RequestBuilder('PUT', '/raw', 'http://localhost'))
            ->withRaw('<xml>value</xml>', 'application/xml')
            ->build();

        self::assertSame('application/xml', $raw->getHeaderLine('Content-Type'));
        self::assertSame('<xml>value</xml>', (string) $raw->getBody());
        self::assertNull($raw->getParsedBody());

        $plain = (new RequestBuilder('POST', '/raw', 'http://localhost'))->withRaw('plain')->build();
        self::assertFalse($plain->hasHeader('Content-Type'));
        self::assertSame('plain', (string) $plain->getBody());
    }

    #[Test]
    public function itBuildsMultipartRequestsWithFieldsAndFiles(): void
    {
        $request = (new RequestBuilder('POST', '/upload', 'http://localhost'))
            ->withMultipart(['title' => 'Report', 'meta' => ['public' => true]])
            ->withFile('document', 'file-contents', 'report.txt', 'text/plain')
            ->withFile('extra', 'second', 'second.bin')
            ->build();

        $contentType = $request->getHeaderLine('Content-Type');
        self::assertStringStartsWith('multipart/form-data; boundary=', $contentType);
        $boundary = substr($contentType, strlen('multipart/form-data; boundary='));
        $body = (string) $request->getBody();

        self::assertStringContainsString('--' . $boundary, $body);
        self::assertStringContainsString('Content-Disposition: form-data; name="title"', $body);
        self::assertStringContainsString("\r\n\r\nReport\r\n", $body);
        self::assertStringContainsString('name="meta[public]"', $body);
        self::assertStringContainsString("\r\n\r\n1\r\n", $body);
        self::assertStringContainsString('name="document"; filename="report.txt"', $body);
        self::assertStringContainsString('Content-Type: text/plain', $body);
        self::assertStringContainsString("\r\n\r\nfile-contents\r\n", $body);
        self::assertStringContainsString('filename="second.bin"', $body);
        self::assertStringEndsWith('--' . $boundary . "--\r\n", $body);

        $parsed = $request->getParsedBody();
        self::assertIsArray($parsed);
        self::assertSame('Report', $parsed['title']);

        $files = $request->getUploadedFiles();
        self::assertArrayHasKey('document', $files);
        self::assertArrayHasKey('extra', $files);
        $document = $files['document'];
        self::assertInstanceOf(UploadedFileInterface::class, $document);
        self::assertSame('report.txt', $document->getClientFilename());
        self::assertSame('text/plain', $document->getClientMediaType());
        self::assertSame(strlen('file-contents'), $document->getSize());
        self::assertSame('file-contents', $document->getStream()->getContents());
        $extra = $files['extra'];
        self::assertInstanceOf(UploadedFileInterface::class, $extra);
        self::assertSame('application/octet-stream', $extra->getClientMediaType());
    }

    #[Test]
    public function itSupportsMultipleFilesForSameFieldAndFilesAfterForm(): void
    {
        $first = new UploadedFile(new Stream('one'), 3, UPLOAD_ERR_OK, 'one.txt', 'text/plain');
        $second = new UploadedFile(new Stream('two'), 3, UPLOAD_ERR_OK, 'two.txt', 'text/plain');
        $request = (new RequestBuilder('POST', '/upload', 'http://localhost'))
            ->withForm(['title' => 'Report'])
            ->withUploadedFile('documents', $first)
            ->withUploadedFile('documents', $second)
            ->build();

        $files = $request->getUploadedFiles();
        self::assertIsArray($files['documents']);
        self::assertCount(2, $files['documents']);
        self::assertInstanceOf(UploadedFileInterface::class, $files['documents'][0]);
        self::assertSame('one.txt', $files['documents'][0]->getClientFilename());
        self::assertSame('two.txt', $files['documents'][1]->getClientFilename());

        $body = (string) $request->getBody();
        self::assertStringContainsString('name="title"', $body);
        self::assertStringContainsString('name="documents[]"; filename="one.txt"', $body);
        self::assertStringContainsString('name="documents[]"; filename="two.txt"', $body);
        $parsedBody = $request->getParsedBody();
        self::assertIsArray($parsedBody);
        self::assertSame('Report', $parsedBody['title'] ?? null);
    }

    #[Test]
    public function itPreservesUploadedFileStreamPositionAfterRendering(): void
    {
        $file = new UploadedFile(new Stream('content'), 7, UPLOAD_ERR_OK, 'file.txt', 'text/plain');
        $request = (new RequestBuilder('POST', '/upload', 'http://localhost'))
            ->withUploadedFile('file', $file)
            ->build();
        $uploaded = $request->getUploadedFiles()['file'];
        self::assertInstanceOf(UploadedFileInterface::class, $uploaded);
        $stream = $uploaded->getStream();
        self::assertSame(0, $stream->tell());
        self::assertSame('content', $stream->getContents());
    }

    #[Test]
    public function itAttachesSessionAndRejectsInvalidUploadMode(): void
    {
        $session = new Session('session-id');
        $session->set('user', 7);
        $request = (new RequestBuilder('GET', '/', 'http://localhost'))
            ->withSession($session)
            ->build();

        self::assertSame($session, $request->getAttribute(Session::class));

        try {
            (new RequestBuilder('POST', '/', 'http://localhost'))
                ->withJson(['a' => 1])
                ->withUploadedFile('file', new UploadedFile(new Stream('x'), 1, UPLOAD_ERR_OK, 'x.txt'));
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function itCreatesReusableIndependentRequestsAndTestRequestWrapper(): void
    {
        $builder = (new RequestBuilder('POST', '/items', 'http://localhost'))
            ->withJson(['name' => 'Widget'])
            ->withHeader('X-Test', 'yes')
            ->withCookie('session', 'abc')
            ->withQueryParam('dry', '1')
            ->withRemoteAddr('192.168.1.10');

        $first = $builder->build();
        $second = $builder->build();
        self::assertNotSame($first, $second);
        self::assertNotSame($first->getBody(), $second->getBody());
        self::assertSame((string) $first->getBody(), (string) $second->getBody());

        $testRequest = new TestRequest($first);
        self::assertSame($first, $testRequest->getRequest());
        self::assertSame($first, $testRequest->toPsr7());
        self::assertSame('POST', $testRequest->method());
        self::assertSame('/items', $testRequest->path());
        self::assertSame('http://localhost/items?dry=1', (string) $testRequest->uri());
        self::assertSame('yes', $testRequest->header('X-Test'));
        self::assertSame(['yes'], $testRequest->headerValues('X-Test'));
        self::assertSame('yes', $testRequest->headerLine('X-Test'));
        $firstBody = $testRequest->body();
        self::assertSame('{"name":"Widget"}', $firstBody);
        $secondBody = $testRequest->body();
        self::assertSame($firstBody, $secondBody);
        self::assertSame('Widget', $testRequest->json('name'));
        self::assertSame(['name' => 'Widget'], $testRequest->json());
        self::assertSame(['name' => 'Widget'], $testRequest->parsedBody());
        self::assertSame(['session' => 'abc'], $testRequest->cookies());
        self::assertSame(['dry' => '1'], $testRequest->query());
        self::assertSame('192.168.1.10', $testRequest->serverParam('REMOTE_ADDR'));
        self::assertNull($testRequest->attribute('missing'));
        self::assertNull($testRequest->file('missing'));
        self::assertSame($first->getHeaders(), $testRequest->headers());
        self::assertNull($testRequest->json('missing.path', null));
        self::assertSame('fallback', $testRequest->json('missing.path', 'fallback'));
    }

    #[Test]
    public function testRequestJsonThrowsOnInvalidPayload(): void
    {
        $request = new TestRequest((new RequestBuilder('POST', '/', 'http://localhost'))->withRaw('not-json')->build());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Request body is not valid JSON');
        $request->json();
    }

    #[Test]
    public function itPreservesMultipleAttributesAndHeaderListOrder(): void
    {
        $request = (new RequestBuilder('GET', '/attributes', 'http://localhost'))
            ->withAttribute('first', 1)
            ->withAttribute('second', ['nested' => true])
            ->withHeader('X-List', 'one')
            ->withAddedHeader('X-List', 'two')
            ->build();

        self::assertSame(1, $request->getAttribute('first'));
        self::assertSame(['nested' => true], $request->getAttribute('second'));
        self::assertNull($request->getAttribute('missing'));
        self::assertSame(['one', 'two'], $request->getHeader('X-List'));
    }

    #[Test]
    public function itRejectsEmptyMethodAndRemoteAddress(): void
    {
        self::assertSame(
            '{"ok":true}',
            (string) (new RequestBuilder('post', 'http://localhost/test'))
                ->withJson(['ok' => true])
                ->build()
                ->getBody(),
        );

        try {
            new RequestBuilder('', '/');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            (new RequestBuilder('GET', '/'))->withRemoteAddr(' ');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }
}
