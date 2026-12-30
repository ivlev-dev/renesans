<?php

declare(strict_types=1);

namespace Renesans\Http\Message\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\RequestFactory;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ResponseFactory;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\ServerRequestFactory;
use Renesans\Http\Message\Stream;
use Renesans\Http\Message\StreamFactory;
use Renesans\Http\Message\UploadedFile;
use Renesans\Http\Message\UploadedFileFactory;
use Renesans\Http\Message\Uri;
use Renesans\Http\Message\UriFactory;
use RuntimeException;

final class FactoryTest extends TestCase
{
    #[Test]
    public function factoriesImplementPsrInterfaces(): void
    {
        self::assertInstanceOf(RequestFactoryInterface::class, new RequestFactory());
        self::assertInstanceOf(ResponseFactoryInterface::class, new ResponseFactory());
        self::assertInstanceOf(ServerRequestFactoryInterface::class, new ServerRequestFactory());
        self::assertInstanceOf(StreamFactoryInterface::class, new StreamFactory());
        self::assertInstanceOf(UploadedFileFactoryInterface::class, new UploadedFileFactory());
        self::assertInstanceOf(UriFactoryInterface::class, new UriFactory());
    }

    #[Test]
    public function requestFactoryCreatesRequest(): void
    {
        $factory = new RequestFactory();
        $request = $factory->createRequest('GET', 'http://example.com/path');
        self::assertInstanceOf(RequestInterface::class, $request);
        self::assertInstanceOf(Request::class, $request);
        self::assertSame('GET', $request->getMethod());
        self::assertSame('http://example.com/path', (string) $request->getUri());

        $withUri = $factory->createRequest('POST', new Uri('http://example.com/other'));
        self::assertSame('http://example.com/other', (string) $withUri->getUri());
    }

    #[Test]
    public function requestFactoryRejectsInvalidUri(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new RequestFactory())->createRequest('GET', 42);
    }

    #[Test]
    public function responseFactoryCreatesResponse(): void
    {
        $factory = new ResponseFactory();
        $response = $factory->createResponse();
        self::assertInstanceOf(ResponseInterface::class, $response);
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('OK', $response->getReasonPhrase());
        self::assertSame('1.1', $response->getProtocolVersion());
        self::assertSame('', (string) $response->getBody());
        self::assertSame([], $response->getHeaders());

        $created = $factory->createResponse(201, 'Created Custom');
        self::assertSame(201, $created->getStatusCode());
        self::assertSame('Created Custom', $created->getReasonPhrase());

        $notFound = $factory->createResponse(404);
        self::assertSame('Not Found', $notFound->getReasonPhrase());
    }

    #[Test]
    public function serverRequestFactoryCreatesServerRequest(): void
    {
        $factory = new ServerRequestFactory();
        $request = $factory->createServerRequest('POST', '/submit', ['HTTP_HOST' => 'example.com']);
        self::assertInstanceOf(ServerRequestInterface::class, $request);
        self::assertInstanceOf(ServerRequest::class, $request);
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/submit', $request->getUri()->getPath());
        self::assertSame(['HTTP_HOST' => 'example.com'], $request->getServerParams());

        $withUri = $factory->createServerRequest('GET', new Uri('http://example.com/?a=1'));
        self::assertSame(['a' => '1'], $withUri->getQueryParams());
    }

    #[Test]
    public function serverRequestFactoryRejectsInvalidUri(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ServerRequestFactory())->createServerRequest('GET', 42);
    }

    #[Test]
    public function streamFactoryCreatesStreamFromContent(): void
    {
        $factory = new StreamFactory();
        $empty = $factory->createStream();
        self::assertInstanceOf(StreamInterface::class, $empty);
        self::assertInstanceOf(Stream::class, $empty);
        self::assertSame('', (string) $empty);

        $stream = $factory->createStream('hello');
        self::assertSame('hello', (string) $stream);
        self::assertSame(5, $stream->getSize());
    }

    #[Test]
    public function streamFactoryCreatesStreamFromFile(): void
    {
        $path = sys_get_temp_dir() . '/renesans_stream_' . bin2hex(random_bytes(8)) . '.txt';
        file_put_contents($path, 'file-data');
        try {
            $factory = new StreamFactory();
            $stream = $factory->createStreamFromFile($path);
            self::assertInstanceOf(Stream::class, $stream);
            self::assertSame('file-data', $stream->getContents());
            self::assertSame(9, $stream->getSize());
            $stream->close();

            $writeStream = $factory->createStreamFromFile($path, 'r');
            self::assertTrue($writeStream->isReadable());
            $writeStream->close();
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function streamFactoryRejectsMissingFile(): void
    {
        $this->expectException(RuntimeException::class);
        (new StreamFactory())->createStreamFromFile('/tmp/renesans-missing-' . bin2hex(random_bytes(8)));
    }

    #[Test]
    public function streamFactorySupportsWriteAppendAndCreateModes(): void
    {
        $path = sys_get_temp_dir() . '/renesans_stream_write_' . bin2hex(random_bytes(8)) . '.txt';
        $factory = new StreamFactory();

        try {
            $write = $factory->createStreamFromFile($path, 'w');
            self::assertTrue($write->isWritable());
            self::assertSame(4, $write->write('data'));
            $write->close();
            self::assertSame('data', file_get_contents($path));

            $append = $factory->createStreamFromFile($path, 'a');
            self::assertSame(5, $append->write('-more'));
            $append->close();
            self::assertSame('data-more', file_get_contents($path));

            $createPath = sys_get_temp_dir() . '/renesans_stream_create_' . bin2hex(random_bytes(8)) . '.txt';
            $create = $factory->createStreamFromFile($createPath, 'x');
            self::assertSame(3, $create->write('new'));
            $create->close();
            self::assertSame('new', file_get_contents($createPath));
            @unlink($createPath);
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function streamFactoryRejectsEmptyFilename(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new StreamFactory())->createStreamFromFile('');
    }

    #[Test]
    public function streamFactoryRejectsEmptyMode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new StreamFactory())->createStreamFromFile(__FILE__, '');
    }

    #[Test]
    public function streamFactoryCreatesStreamFromResource(): void
    {
        $resource = fopen('php://temp', 'r+b');
        self::assertNotFalse($resource);
        fwrite($resource, 'res');
        rewind($resource);

        $stream = (new StreamFactory())->createStreamFromResource($resource);
        self::assertInstanceOf(Stream::class, $stream);
        self::assertSame('res', $stream->getContents());
        $stream->close();
    }

    #[Test]
    public function streamFactoryRejectsInvalidResource(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->createStreamFromResource('not-a-resource');
    }

    #[Test]
    public function streamFactoryRejectsNonStreamResource(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('GD not available');
        }
        $image = imagecreatetruecolor(1, 1);
        $this->expectException(InvalidArgumentException::class);
        $this->createStreamFromResource($image);
    }

    #[Test]
    public function uploadedFileFactoryCreatesUploadedFile(): void
    {
        $factory = new UploadedFileFactory();
        $stream = new Stream('hello');
        $file = $factory->createUploadedFile($stream, null, UPLOAD_ERR_OK, 'a.txt', 'text/plain');
        self::assertInstanceOf(UploadedFileInterface::class, $file);
        self::assertInstanceOf(UploadedFile::class, $file);
        self::assertSame(5, $file->getSize());
        self::assertSame(UPLOAD_ERR_OK, $file->getError());
        self::assertSame('a.txt', $file->getClientFilename());
        self::assertSame('text/plain', $file->getClientMediaType());

        $explicitSize = $factory->createUploadedFile($stream, 100);
        self::assertSame(100, $explicitSize->getSize());
        self::assertSame(UPLOAD_ERR_OK, $explicitSize->getError());
        self::assertNull($explicitSize->getClientFilename());
    }

    #[Test]
    public function uploadedFileFactoryUnknownSizeDefaultsToZero(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$left, $right] = $pair;
        $stream = new Stream($left);
        self::assertNull($stream->getSize());

        $file = (new UploadedFileFactory())->createUploadedFile($stream);
        self::assertSame(0, $file->getSize());
        $stream->close();
        fclose($right);
    }

    #[Test]
    public function uriFactoryCreatesUri(): void
    {
        $factory = new UriFactory();
        $empty = $factory->createUri();
        self::assertInstanceOf(UriInterface::class, $empty);
        self::assertInstanceOf(Uri::class, $empty);
        self::assertSame('', (string) $empty);

        $uri = $factory->createUri('https://example.com/path?q=1#f');
        self::assertSame('https://example.com/path?q=1#f', (string) $uri);
        self::assertSame('https', $uri->getScheme());
    }

    private function createStreamFromResource(mixed $resource): StreamInterface
    {
        return (new StreamFactory())->createStreamFromResource($resource);
    }
}
