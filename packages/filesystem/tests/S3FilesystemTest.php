<?php

declare(strict_types=1);

namespace Renesans\Filesystem\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Renesans\Filesystem\Exception\FileNotFoundException;
use Renesans\Filesystem\Exception\InvalidConfigurationException;
use Renesans\Filesystem\Exception\InvalidPathException;
use Renesans\Filesystem\Exception\S3Exception;
use Renesans\Filesystem\Exception\UnableToReadFileException;
use Renesans\Filesystem\FileMetadata;
use Renesans\Filesystem\S3\S3Filesystem;
use Renesans\Filesystem\S3\S3Options;
use Renesans\Filesystem\Tests\Support\FakeHttpClient;
use Renesans\Filesystem\Tests\Support\NoBufferStream;
use Renesans\Filesystem\Tests\Support\NonSeekableStream;
use Renesans\Filesystem\Visibility;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\Stream;
use RuntimeException;

final class S3FilesystemTest extends TestCase
{
    private const NOW = 1_700_000_000;

    public function testPutSignsRequestAndSendsHeaders(): void
    {
        $client = new FakeHttpClient(static fn (): ResponseInterface => new Response(200));
        $filesystem = $this->filesystem($client);

        $filesystem->put('folder/hello world.txt', 'hi', [
            'contentType' => 'text/plain',
            'visibility' => Visibility::Public,
            'metadata' => ['Author' => 'John'],
        ]);

        $request = $client->lastRequest();
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('http://localhost:9000/test-bucket/folder/hello%20world.txt', (string) $request->getUri());
        self::assertSame('localhost:9000', $request->getHeaderLine('Host'));
        self::assertSame('text/plain', $request->getHeaderLine('Content-Type'));
        self::assertSame('public-read', $request->getHeaderLine('x-amz-acl'));
        self::assertSame('John', $request->getHeaderLine('x-amz-meta-author'));
        self::assertSame(hash('sha256', 'hi'), $request->getHeaderLine('x-amz-content-sha256'));
        self::assertSame('20231114T221320Z', $request->getHeaderLine('x-amz-date'));
        self::assertStringStartsWith(
            'AWS4-HMAC-SHA256 Credential=AKID/20231114/us-east-1/s3/aws4_request, SignedHeaders=',
            $request->getHeaderLine('Authorization'),
        );
        self::assertStringContainsString('host', $request->getHeaderLine('Authorization'));
        self::assertSame('hi', (string) $request->getBody());
        $this->assertValidSignature($request, 'AKID', 'SECRET', 'us-east-1');
    }

    public function testDefaultAclAndPutFile(): void
    {
        $capturedBody = null;
        $client = new FakeHttpClient(static function (RequestInterface $request) use (&$capturedBody): ResponseInterface {
            $capturedBody = (string) $request->getBody();

            return new Response(200);
        });
        $filesystem = $this->filesystem($client, ['defaultAcl' => 'public-read']);

        $source = sys_get_temp_dir() . '/renesans-s3-source-' . bin2hex(random_bytes(6)) . '.txt';
        file_put_contents($source, 'file contents');

        try {
            $filesystem->putFile('from-file.txt', $source);
        } finally {
            @unlink($source);
        }

        $request = $client->lastRequest();
        self::assertSame('PUT', $request->getMethod());
        self::assertInstanceOf(StreamInterface::class, $request->getBody());
        self::assertSame('file contents', $capturedBody);
        self::assertSame('public-read', $request->getHeaderLine('x-amz-acl'));

        $missing = $this->filesystem($client);
        $this->expectException(FileNotFoundException::class);
        $missing->putFile('x.txt', '/nonexistent/source.txt');
    }

    public function testPutFileClosesOwnedStreamOnSuccessAndFailure(): void
    {
        $source = sys_get_temp_dir() . '/renesans-s3-source-' . bin2hex(random_bytes(6)) . '.txt';
        file_put_contents($source, 'resource-close-payload');
        $baseline = count(get_resources('stream'));
        $captured = null;

        try {
            $client = new FakeHttpClient(static function (RequestInterface $request) use (&$captured): ResponseInterface {
                $captured = (string) $request->getBody();

                return new Response(200);
            });
            $this->filesystem($client)->putFile('ok.txt', $source);

            self::assertSame('resource-close-payload', $captured);
            self::assertSame($baseline, count(get_resources('stream')));

            $networkFailure = new FakeHttpClient(static function (): ResponseInterface {
                throw new class ('connection refused') extends RuntimeException implements ClientExceptionInterface {
                };
            });

            try {
                $this->filesystem($networkFailure)->putFile('fail.txt', $source);
                self::fail('Expected S3Exception');
            } catch (S3Exception) {
                self::addToAssertionCount(1);
            }

            self::assertSame($baseline, count(get_resources('stream')));

            $denied = new FakeHttpClient(static fn (): ResponseInterface => new Response(
                403,
                [],
                '<Error><Code>AccessDenied</Code><Message>Denied</Message></Error>',
            ));

            try {
                $this->filesystem($denied)->putFile('denied.txt', $source);
                self::fail('Expected S3Exception');
            } catch (S3Exception) {
                self::addToAssertionCount(1);
            }

            self::assertSame($baseline, count(get_resources('stream')));
        } finally {
            @unlink($source);
        }
    }

    public function testPutDoesNotCloseCallerOwnedStream(): void
    {
        $client = new FakeHttpClient(static fn (): ResponseInterface => new Response(200));
        $filesystem = $this->filesystem($client);
        $stream = new Stream('caller-owned');

        $filesystem->put('owned.txt', $stream);

        self::assertTrue($stream->isReadable());
        $stream->rewind();
        self::assertSame('caller-owned', $stream->getContents());
    }

    public function testPutStreamsSeekableBodyWithoutBuffering(): void
    {
        $client = new FakeHttpClient(static fn (): ResponseInterface => new Response(200));
        $filesystem = $this->filesystem($client);
        $stream = new NoBufferStream('streamed payload');

        $filesystem->put('stream.txt', $stream);

        $request = $client->lastRequest();
        self::assertSame($stream, $request->getBody());
        self::assertSame(0, $stream->tell());
        self::assertGreaterThan(0, $stream->reads);
        self::assertSame(hash('sha256', 'streamed payload'), $request->getHeaderLine('x-amz-content-sha256'));
        self::assertSame('16', $request->getHeaderLine('content-length'));
        $this->assertValidSignature($request, 'AKID', 'SECRET', 'us-east-1');
    }

    public function testPutNonSeekableStreamUsesUnsignedPayload(): void
    {
        $client = new FakeHttpClient(static fn (): ResponseInterface => new Response(200));
        $filesystem = $this->filesystem($client);
        $stream = new NonSeekableStream('streamed payload');

        $filesystem->put('stream.txt', $stream);

        $request = $client->lastRequest();
        self::assertSame($stream, $request->getBody());
        self::assertSame('UNSIGNED-PAYLOAD', $request->getHeaderLine('x-amz-content-sha256'));
        $this->assertValidSignature($request, 'AKID', 'SECRET', 'us-east-1');
    }

    public function testWriteStreamExclusiveUsesConditionalPut(): void
    {
        $client = new FakeHttpClient(static function (RequestInterface $request): ResponseInterface {
            return new Response($request->getHeaderLine('if-none-match') === '*' ? 412 : 400);
        });
        $filesystem = $this->filesystem($client);

        self::assertFalse($filesystem->writeStreamExclusive('existing.txt', new Stream('first')));
        $first = $client->lastRequest();
        self::assertSame('*', $first->getHeaderLine('if-none-match'));
        self::assertSame('first', (string) $first->getBody());

        $okClient = new FakeHttpClient(static fn (): ResponseInterface => new Response(200));
        $okFilesystem = $this->filesystem($okClient);
        self::assertTrue($okFilesystem->writeStreamExclusive('new.txt', new Stream('second')));
    }

    public function testVirtualHostAndPrefix(): void
    {
        $client = new FakeHttpClient(static fn (): ResponseInterface => new Response(200));
        $filesystem = $this->filesystem($client, [
            'endpoint' => 'https://s3.example.com',
            'bucket' => 'mybucket',
            'pathStyle' => false,
            'prefix' => 'uploads',
        ]);

        self::assertTrue($filesystem->exists('a.txt'));
        self::assertSame('uploads/a.txt', $filesystem->path('a.txt'));
        self::assertSame('uploads', $filesystem->path(''));

        $request = $client->lastRequest();
        self::assertSame('HEAD', $request->getMethod());
        self::assertSame('https://mybucket.s3.example.com/uploads/a.txt', (string) $request->getUri());
        self::assertSame('mybucket.s3.example.com', $request->getHeaderLine('Host'));
        $this->assertValidSignature($request, 'AKID', 'SECRET', 'us-east-1');
    }

    public function testGetReadAndNotFound(): void
    {
        $client = new FakeHttpClient(static function (RequestInterface $request): ResponseInterface {
            if (str_ends_with($request->getUri()->getPath(), '/file.txt')) {
                return new Response(200, ['Content-Type' => 'text/plain'], 'hello');
            }

            return new Response(404, [], '<Error><Code>NoSuchKey</Code><Message>Key not found</Message><RequestId>R1</RequestId></Error>');
        });
        $filesystem = $this->filesystem($client);

        self::assertSame('hello', $filesystem->get('file.txt'));
        self::assertSame('hello', (string) $filesystem->read('file.txt'));

        foreach (['missing.txt'] as $path) {
            try {
                $filesystem->get($path);
                self::fail('Expected FileNotFoundException');
            } catch (FileNotFoundException) {
                self::addToAssertionCount(1);
            }

            try {
                $filesystem->read($path);
                self::fail('Expected FileNotFoundException');
            } catch (FileNotFoundException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testErrorXmlMapsToS3Exception(): void
    {
        $client = new FakeHttpClient(static fn (): ResponseInterface => new Response(
            403,
            [],
            '<Error><Code>AccessDenied</Code><Message>Access Denied</Message><RequestId>REQ123</RequestId></Error>',
        ));
        $filesystem = $this->filesystem($client);

        try {
            $filesystem->get('secret.txt');
            self::fail('Expected S3Exception');
        } catch (S3Exception $exception) {
            self::assertSame(403, $exception->statusCode());
            self::assertSame(403, $exception->getStatusCode());
            self::assertSame('AccessDenied', $exception->errorCode());
            self::assertSame('AccessDenied', $exception->getErrorCode());
            self::assertSame('REQ123', $exception->requestId());
            self::assertSame('REQ123', $exception->getRequestId());
            self::assertStringContainsString('AccessDenied', $exception->getMessage());
            self::assertStringContainsString('Access Denied', $exception->getMessage());
        }
    }

    public function testNetworkExceptionMapsToS3Exception(): void
    {
        $client = new FakeHttpClient(static function (): ResponseInterface {
            throw new class ('connection refused') extends RuntimeException implements ClientExceptionInterface {
            };
        });
        $filesystem = $this->filesystem($client);

        try {
            $filesystem->get('a.txt');
            self::fail('Expected S3Exception');
        } catch (S3Exception $exception) {
            self::assertSame(0, $exception->statusCode());
            self::assertStringContainsString('connection refused', $exception->getMessage());
            self::assertNotNull($exception->getPrevious());
        }
    }

    public function testHeadMetadataAndExists(): void
    {
        $client = new FakeHttpClient(static function (RequestInterface $request): ResponseInterface {
            $path = $request->getUri()->getPath();
            if ($path === '/test-bucket/file.txt') {
                return new Response(200, [
                    'Content-Length' => '7',
                    'Last-Modified' => 'Wed, 21 Oct 2015 07:28:00 GMT',
                    'Content-Type' => 'text/plain; charset=utf-8',
                ], '');
            }
            if ($path === '/test-bucket/missing.txt') {
                return new Response(404, [], '<Error><Code>NoSuchKey</Code><Message>missing</Message></Error>');
            }

            return new Response(500, [], '<Error><Code>InternalError</Code><Message>boom</Message><RequestId>R5</RequestId></Error>');
        });
        $filesystem = $this->filesystem($client);

        self::assertTrue($filesystem->exists('file.txt'));
        self::assertFalse($filesystem->missing('file.txt'));
        self::assertFalse($filesystem->exists('missing.txt'));
        self::assertTrue($filesystem->missing('missing.txt'));
        self::assertSame(7, $filesystem->size('file.txt'));
        self::assertSame(strtotime('Wed, 21 Oct 2015 07:28:00 GMT'), $filesystem->lastModified('file.txt'));
        self::assertSame('text/plain', $filesystem->mimeType('file.txt'));

        try {
            $filesystem->size('missing.txt');
            self::fail('Expected FileNotFoundException');
        } catch (FileNotFoundException) {
            self::addToAssertionCount(1);
        }

        try {
            $filesystem->size('error.txt');
            self::fail('Expected S3Exception');
        } catch (S3Exception $exception) {
            self::assertSame(500, $exception->statusCode());
            self::assertSame('InternalError', $exception->errorCode());
            self::assertSame('R5', $exception->requestId());
        }
    }

    public function testCopyAndMove(): void
    {
        $client = new FakeHttpClient(static function (RequestInterface $request): ResponseInterface {
            if ($request->getMethod() === 'DELETE') {
                return new Response(204);
            }

            return new Response(200, [], '<CopyObjectResult><ETag>"abc"</ETag></CopyObjectResult>');
        });
        $filesystem = $this->filesystem($client);

        $filesystem->copy('a b.txt', 'c.txt', ['contentType' => 'text/plain']);
        $copyRequest = $client->lastRequest();
        self::assertSame('PUT', $copyRequest->getMethod());
        self::assertSame('/test-bucket/c.txt', $copyRequest->getUri()->getPath());
        self::assertSame('/test-bucket/a%20b.txt', $copyRequest->getHeaderLine('x-amz-copy-source'));
        self::assertSame('REPLACE', $copyRequest->getHeaderLine('x-amz-metadata-directive'));
        self::assertSame('text/plain', $copyRequest->getHeaderLine('Content-Type'));
        self::assertSame('', (string) $copyRequest->getBody());
        $this->assertValidSignature($copyRequest, 'AKID', 'SECRET', 'us-east-1');

        $filesystem->move('a.txt', 'b.txt');
        self::assertCount(3, $client->requests());
        $moveCopy = $client->requests()[1];
        $moveDelete = $client->requests()[2];
        self::assertSame('PUT', $moveCopy->getMethod());
        self::assertSame('/test-bucket/b.txt', $moveCopy->getUri()->getPath());
        self::assertSame('DELETE', $moveDelete->getMethod());
        self::assertSame('/test-bucket/a.txt', $moveDelete->getUri()->getPath());
        $this->assertValidSignature($moveDelete, 'AKID', 'SECRET', 'us-east-1');
    }

    public function testCopyErrors(): void
    {
        $notFound = $this->filesystem(new FakeHttpClient(static fn (): ResponseInterface => new Response(404)));
        try {
            $notFound->copy('missing.txt', 'copy.txt');
            self::fail('Expected FileNotFoundException');
        } catch (FileNotFoundException) {
            self::addToAssertionCount(1);
        }

        $errorXml = $this->filesystem(new FakeHttpClient(static fn (): ResponseInterface => new Response(
            200,
            [],
            '<Error><Code>InternalError</Code><Message>copy failed</Message><RequestId>R2</RequestId></Error>',
        )));
        try {
            $errorXml->copy('a.txt', 'b.txt');
            self::fail('Expected S3Exception');
        } catch (S3Exception $exception) {
            self::assertSame('InternalError', $exception->errorCode());
            self::assertSame('R2', $exception->requestId());
        }
    }

    public function testDeleteAndDeleteDirectory(): void
    {
        $client = new FakeHttpClient(function (RequestInterface $request): ResponseInterface {
            $path = $request->getUri()->getPath();
            if ($request->getMethod() === 'DELETE') {
                return new Response($path === '/test-bucket/missing.txt' ? 404 : 204);
            }
            if ($request->getMethod() === 'GET') {
                return new Response(200, [], $this->listXml([
                    ['key' => 'docs/', 'size' => 0],
                    ['key' => 'docs/a.txt', 'size' => 3],
                    ['key' => 'docs/sub/b c.txt', 'size' => 4],
                ]));
            }

            return new Response(200, [], '<DeleteResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"></DeleteResult>');
        });
        $filesystem = $this->filesystem($client);
        $client->clearRequests();

        self::assertTrue($filesystem->delete('a.txt'));
        self::assertSame('DELETE', $client->lastRequest()->getMethod());
        self::assertFalse($filesystem->delete('missing.txt'));
        self::assertFalse($filesystem->delete(['a.txt', 'missing.txt']));

        $client->clearRequests();
        self::assertTrue($filesystem->deleteDirectory('docs'));
        self::assertCount(2, $client->requests());

        $listRequest = $client->requests()[0];
        self::assertSame('GET', $listRequest->getMethod());
        self::assertSame('/test-bucket', $listRequest->getUri()->getPath());
        $listQuery = [];
        parse_str($listRequest->getUri()->getQuery(), $listQuery);
        self::assertSame('2', $listQuery['list-type']);
        self::assertSame('docs/', $listQuery['prefix']);
        self::assertArrayNotHasKey('delimiter', $listQuery);
        $this->assertValidSignature($listRequest, 'AKID', 'SECRET', 'us-east-1');

        $deleteRequest = $client->requests()[1];
        self::assertSame('POST', $deleteRequest->getMethod());
        self::assertSame('/test-bucket', $deleteRequest->getUri()->getPath());
        self::assertSame('delete=', $deleteRequest->getUri()->getQuery());
        self::assertSame('application/xml', $deleteRequest->getHeaderLine('Content-Type'));
        $body = (string) $deleteRequest->getBody();
        self::assertStringContainsString('<Quiet>true</Quiet>', $body);
        self::assertStringContainsString('<Key>docs/a.txt</Key>', $body);
        self::assertStringContainsString('<Key>docs/sub/b c.txt</Key>', $body);
        self::assertSame(base64_encode(md5($body, true)), $deleteRequest->getHeaderLine('Content-MD5'));
        $this->assertValidSignature($deleteRequest, 'AKID', 'SECRET', 'us-east-1');
    }

    public function testDeleteDirectoryErrorsAndProtection(): void
    {
        $errorClient = new FakeHttpClient(function (RequestInterface $request): ResponseInterface {
            if ($request->getMethod() === 'GET') {
                return new Response(200, [], $this->listXml([['key' => 'docs/a.txt', 'size' => 1]]));
            }

            return new Response(200, [], '<DeleteResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Error><Key>docs/a.txt</Key><Code>AccessDenied</Code><Message>Denied</Message><RequestId>R9</RequestId></Error></DeleteResult>');
        });
        $filesystem = $this->filesystem($errorClient);

        try {
            $filesystem->deleteDirectory('docs');
            self::fail('Expected S3Exception');
        } catch (S3Exception $exception) {
            self::assertSame('AccessDenied', $exception->errorCode());
            self::assertSame('R9', $exception->requestId());
        }

        $this->expectException(InvalidPathException::class);
        $filesystem->deleteDirectory('');
    }

    public function testListContentsNonRecursiveWithDelimiter(): void
    {
        $client = new FakeHttpClient(fn (): ResponseInterface => new Response(200, [], $this->listXml([
            ['key' => 'a.txt', 'size' => 5, 'lastModified' => '2023-11-14T22:13:20.000Z'],
            ['key' => 'docs/', 'size' => 0],
        ], ['docs/'])));
        $filesystem = $this->filesystem($client);
        $client->clearRequests();

        $items = iterator_to_array($filesystem->listContents());
        $paths = array_map(static fn (FileMetadata $m): string => $m->path, $items);
        self::assertEqualsCanonicalizing(['a.txt', 'docs'], $paths);

        foreach ($items as $item) {
            if ($item->path === 'a.txt') {
                self::assertFalse($item->isDirectory);
                self::assertSame(5, $item->size);
                self::assertSame(strtotime('2023-11-14T22:13:20Z'), $item->lastModified);
            } else {
                self::assertTrue($item->isDirectory);
                self::assertSame(0, $item->size);
            }
        }

        $query = [];
        parse_str($client->lastRequest()->getUri()->getQuery(), $query);
        self::assertSame('2', $query['list-type']);
        self::assertSame('/', $query['delimiter']);
        self::assertArrayNotHasKey('prefix', $query);
    }

    public function testListContentsSubdirectoryWithPrefix(): void
    {
        $client = new FakeHttpClient(fn (): ResponseInterface => new Response(200, [], $this->listXml([
            ['key' => 'uploads/docs/x.txt', 'size' => 2],
        ], ['uploads/docs/sub/'])));
        $filesystem = $this->filesystem($client, ['prefix' => 'uploads']);
        $client->clearRequests();

        $items = iterator_to_array($filesystem->listContents('docs'));
        $paths = array_map(static fn (FileMetadata $m): string => $m->path, $items);
        self::assertEqualsCanonicalizing(['docs/x.txt', 'docs/sub'], $paths);

        $query = [];
        parse_str($client->lastRequest()->getUri()->getQuery(), $query);
        self::assertSame('uploads/docs/', $query['prefix']);
        self::assertSame('/', $query['delimiter']);
    }

    public function testListContentsRecursivePagination(): void
    {
        $client = new FakeHttpClient(function (RequestInterface $request): ResponseInterface {
            $query = [];
            parse_str($request->getUri()->getQuery(), $query);
            if (($query['continuation-token'] ?? null) === 'tok') {
                return new Response(200, [], $this->listXml([
                    ['key' => 'sub/b.txt', 'size' => 2],
                ], [], false));
            }

            return new Response(200, [], $this->listXml([
                ['key' => 'a.txt', 'size' => 1],
            ], [], true, 'tok'));
        });
        $filesystem = $this->filesystem($client);
        $client->clearRequests();

        $items = iterator_to_array($filesystem->listContents('', true));
        $paths = array_map(static fn (FileMetadata $m): string => $m->path, $items);
        self::assertSame(['a.txt', 'sub/b.txt'], $paths);
        self::assertCount(2, $client->requests());

        $firstQuery = [];
        parse_str($client->requests()[0]->getUri()->getQuery(), $firstQuery);
        self::assertSame('2', $firstQuery['list-type']);
        self::assertArrayNotHasKey('delimiter', $firstQuery);

        $secondQuery = [];
        parse_str($client->requests()[1]->getUri()->getQuery(), $secondQuery);
        self::assertSame('tok', $secondQuery['continuation-token']);
        $this->assertValidSignature($client->requests()[1], 'AKID', 'SECRET', 'us-east-1');
    }

    public function testMakeDirectory(): void
    {
        $client = new FakeHttpClient(static fn (): ResponseInterface => new Response(201));
        $filesystem = $this->filesystem($client);

        self::assertTrue($filesystem->makeDirectory('docs/nested'));
        $request = $client->lastRequest();
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('/test-bucket/docs/nested/', $request->getUri()->getPath());
        self::assertSame('application/x-directory', $request->getHeaderLine('Content-Type'));
        self::assertSame('', (string) $request->getBody());
        $this->assertValidSignature($request, 'AKID', 'SECRET', 'us-east-1');

        self::assertTrue($filesystem->makeDirectory(''));
        self::assertCount(1, $client->requests());
    }

    public function testUrlsAndPresignedUrls(): void
    {
        $client = new FakeHttpClient(static fn (): ResponseInterface => new Response(200));
        $public = $this->filesystem($client, [
            'endpoint' => 'https://s3.example.com',
            'publicBaseUrl' => 'https://cdn.example.com/files',
        ]);
        self::assertSame('https://cdn.example.com/files/folder/a%20b.txt', $public->url('folder/a b.txt'));

        $filesystem = $this->filesystem($client);
        self::assertSame('http://localhost:9000/test-bucket/a%20b.txt', $filesystem->url('a b.txt'));
        self::assertStringStartsWith('http://localhost:9000/test-bucket/a.txt?', $filesystem->url('a.txt', 60));

        $url = $filesystem->temporaryUrl('folder/a b.txt', self::NOW + 3600);
        self::assertStringStartsWith('http://localhost:9000/test-bucket/folder/a%20b.txt?', $url);
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('AWS4-HMAC-SHA256', $query['X-Amz-Algorithm']);
        self::assertSame('AKID/20231114/us-east-1/s3/aws4_request', $query['X-Amz-Credential']);
        self::assertSame('20231114T221320Z', $query['X-Amz-Date']);
        self::assertSame('3600', $query['X-Amz-Expires']);
        self::assertSame('host', $query['X-Amz-SignedHeaders']);
        self::assertIsString($query['X-Amz-Signature']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $query['X-Amz-Signature']);

        $relativeUrl = $filesystem->temporaryUrl('a.txt', 120);
        parse_str((string) parse_url($relativeUrl, PHP_URL_QUERY), $relativeQuery);
        self::assertSame('120', $relativeQuery['X-Amz-Expires']);

        $dateUrl = $filesystem->temporaryUrl('a.txt', new DateTimeImmutable('@' . (self::NOW + 600)));
        parse_str((string) parse_url($dateUrl, PHP_URL_QUERY), $dateQuery);
        self::assertSame('600', $dateQuery['X-Amz-Expires']);
    }

    public function testTemporaryUrlValidatesExpiry(): void
    {
        $filesystem = $this->filesystem(new FakeHttpClient(static fn (): ResponseInterface => new Response(200)));

        foreach ([self::NOW, self::NOW - 10, self::NOW + 604801] as $expires) {
            try {
                $filesystem->temporaryUrl('a.txt', $expires);
                self::fail('Expected InvalidConfigurationException');
            } catch (InvalidConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testPresignedUrlVirtualHostAndSessionToken(): void
    {
        $client = new FakeHttpClient(static fn (): ResponseInterface => new Response(200));
        $filesystem = $this->filesystem($client, [
            'endpoint' => 'https://s3.example.com',
            'bucket' => 'mybucket',
            'pathStyle' => false,
            'sessionToken' => 'TOKEN',
        ]);

        $url = $filesystem->temporaryUrl('a b.txt', 3600);
        self::assertStringStartsWith('https://mybucket.s3.example.com/a%20b.txt?', $url);
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('TOKEN', $query['X-Amz-Security-Token']);
        self::assertSame('host', $query['X-Amz-SignedHeaders']);

        $filesystem->put('a.txt', 'x');
        self::assertSame('TOKEN', $client->lastRequest()->getHeaderLine('x-amz-security-token'));
    }

    public function testOptionsValidationAndEndpointResolution(): void
    {
        $options = new S3Options(bucket: 'bucket', accessKey: 'key', secretKey: 'secret', useSsl: false, endpoint: 'minio:9000');
        self::assertSame('http://minio:9000', $options->resolvedEndpoint());

        $default = new S3Options(bucket: 'bucket', accessKey: 'key', secretKey: 'secret', region: 'eu-west-1');
        self::assertSame('https://s3.eu-west-1.amazonaws.com', $default->resolvedEndpoint());

        $httpExplicit = new S3Options(
            bucket: 'bucket',
            accessKey: 'key',
            secretKey: 'secret',
            endpoint: 'http://localhost:9000',
            allowInsecureHttp: true,
        );
        self::assertSame('http://localhost:9000', $httpExplicit->resolvedEndpoint());

        try {
            new S3Options(bucket: 'bucket', accessKey: 'key', secretKey: 'secret', endpoint: 'http://minio:9000');
            self::fail('Expected InvalidConfigurationException for plaintext S3 endpoint');
        } catch (InvalidConfigurationException) {
            self::addToAssertionCount(1);
        }

        try {
            new S3Options(
                bucket: 'bucket',
                accessKey: 'key',
                secretKey: 'secret',
                endpoint: 'https://user:pass@s3.example.com',
                allowInsecureHttp: true,
            );
            self::fail('Expected InvalidConfigurationException for credentials in URL');
        } catch (InvalidConfigurationException) {
            self::addToAssertionCount(1);
        }

        try {
            new S3Options(bucket: '', accessKey: 'key', secretKey: 'secret');
            self::fail('Expected InvalidConfigurationException');
        } catch (InvalidConfigurationException) {
            self::addToAssertionCount(1);
        }

        try {
            new S3Options(bucket: 'bucket', accessKey: 'key', secretKey: 'secret', prefix: '../escape');
            self::fail('Expected InvalidConfigurationException');
        } catch (InvalidConfigurationException) {
            self::addToAssertionCount(1);
        }

        try {
            $this->filesystem(new FakeHttpClient(static fn (): ResponseInterface => new Response(200)), ['endpoint' => 'ftp://example.com']);
            self::fail('Expected InvalidConfigurationException');
        } catch (InvalidConfigurationException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidConfigurationException::class);
        $this->filesystem(new FakeHttpClient(static fn (): ResponseInterface => new Response(200)), ['endpoint' => 'http://']);
    }

    public function testPathTraversalIsRejected(): void
    {
        $filesystem = $this->filesystem(new FakeHttpClient(static fn (): ResponseInterface => new Response(200)));
        $this->expectException(InvalidPathException::class);
        $filesystem->put('../escape.txt', 'x');
    }

    public function testListFastPathDecodesEntitiesAndFallsBackForComplexXml(): void
    {
        $simple = new FakeHttpClient(static fn (): ResponseInterface => new Response(200, [], '<?xml version="1.0" encoding="UTF-8"?>'
            . '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            . '<Contents><Key>docs/a &amp; b &lt;c&gt;.txt</Key><LastModified>2023-11-14T22:13:20.000Z</LastModified><Size>3</Size></Contents>'
            . '<CommonPrefixes><Prefix>docs/sub&amp;dir/</Prefix></CommonPrefixes>'
            . '<IsTruncated>false</IsTruncated></ListBucketResult>'));
        $filesystem = $this->filesystem($simple);
        $items = iterator_to_array($filesystem->listContents('docs'));
        self::assertCount(2, $items);
        self::assertSame('docs/a & b <c>.txt', $items[0]->path);
        self::assertSame(3, $items[0]->size);
        self::assertSame('docs/sub&dir', $items[1]->path);
        self::assertTrue($items[1]->isDirectory);

        $complex = new FakeHttpClient(static fn (): ResponseInterface => new Response(200, [], '<?xml version="1.0" encoding="UTF-8"?>'
            . '<s3:ListBucketResult xmlns:s3="http://s3.amazonaws.com/doc/2006-03-01/">'
            . '<s3:Contents><s3:Key><![CDATA[docs/cdata.txt]]></s3:Key><s3:Size>2</s3:Size></s3:Contents>'
            . '<s3:IsTruncated>false</s3:IsTruncated></s3:ListBucketResult>'));
        $complexItems = iterator_to_array($this->filesystem($complex)->listContents());
        self::assertCount(1, $complexItems);
        self::assertSame('docs/cdata.txt', $complexItems[0]->path);
        self::assertSame(2, $complexItems[0]->size);
    }

    public function testErrorXmlFastPathAndMalformedXmlFallback(): void
    {
        $client = new FakeHttpClient(static fn (): ResponseInterface => new Response(
            403,
            [],
            '<Error><Code>AccessDenied</Code><Message>Denied &amp; blocked</Message><RequestId>REQ-1</RequestId></Error>',
        ));
        try {
            $this->filesystem($client)->get('secret.txt');
            self::fail('Expected S3Exception');
        } catch (S3Exception $exception) {
            self::assertSame('AccessDenied', $exception->errorCode());
            self::assertStringContainsString('Denied & blocked', $exception->getMessage());
            self::assertSame('REQ-1', $exception->requestId());
        }

        $malformed = new FakeHttpClient(static fn (): ResponseInterface => new Response(500, [], '<Error><Code>Broken'));
        $this->expectException(S3Exception::class);
        $this->filesystem($malformed)->get('secret.txt');
    }

    public function testDeleteResultErrorFastPath(): void
    {
        $client = new FakeHttpClient(function (RequestInterface $request): ResponseInterface {
            if ($request->getMethod() === 'GET') {
                return new Response(200, [], $this->listXml([['key' => 'docs/a.txt', 'size' => 1]]));
            }

            return new Response(200, [], '<DeleteResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
                . '<Error><Key>docs/a.txt</Key><Code>AccessDenied</Code><Message>Denied &amp; denied</Message><RequestId>R99</RequestId></Error></DeleteResult>');
        });

        try {
            $this->filesystem($client)->deleteDirectory('docs');
            self::fail('Expected S3Exception');
        } catch (S3Exception $exception) {
            self::assertSame('AccessDenied', $exception->errorCode());
            self::assertSame('R99', $exception->requestId());
            self::assertStringContainsString('Denied & denied', $exception->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function filesystem(FakeHttpClient $client, array $overrides = []): S3Filesystem
    {
        $options = new S3Options(
            bucket: $overrides['bucket'] ?? 'test-bucket',
            accessKey: $overrides['accessKey'] ?? 'AKID',
            secretKey: $overrides['secretKey'] ?? 'SECRET',
            region: 'us-east-1',
            endpoint: $overrides['endpoint'] ?? 'http://localhost:9000',
            sessionToken: $overrides['sessionToken'] ?? null,
            pathStyle: $overrides['pathStyle'] ?? true,
            prefix: $overrides['prefix'] ?? '',
            publicBaseUrl: $overrides['publicBaseUrl'] ?? null,
            useSsl: $overrides['useSsl'] ?? true,
            defaultAcl: $overrides['defaultAcl'] ?? '',
            allowInsecureHttp: $overrides['allowInsecureHttp'] ?? true,
        );

        return new S3Filesystem($options, $client, static fn (): int => self::NOW);
    }

    /**
     * @param list<array{key: string, size: int, lastModified?: string}> $contents
     * @param list<string> $commonPrefixes
     */
    private function listXml(array $contents, array $commonPrefixes = [], bool $truncated = false, ?string $nextToken = null): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Name>test-bucket</Name>';

        foreach ($contents as $entry) {
            $xml .= '<Contents><Key>' . htmlspecialchars($entry['key'], ENT_XML1) . '</Key>'
                . '<LastModified>' . ($entry['lastModified'] ?? '2023-11-14T22:13:20.000Z') . '</LastModified>'
                . '<Size>' . $entry['size'] . '</Size></Contents>';
        }

        foreach ($commonPrefixes as $prefix) {
            $xml .= '<CommonPrefixes><Prefix>' . htmlspecialchars($prefix, ENT_XML1) . '</Prefix></CommonPrefixes>';
        }

        $xml .= '<IsTruncated>' . ($truncated ? 'true' : 'false') . '</IsTruncated>';
        if ($nextToken !== null) {
            $xml .= '<NextContinuationToken>' . htmlspecialchars($nextToken, ENT_XML1) . '</NextContinuationToken>';
        }
        $xml .= '</ListBucketResult>';

        return $xml;
    }

    private function assertValidSignature(
        RequestInterface $request,
        string $accessKey,
        string $secretKey,
        string $region,
    ): void {
        $authorization = $request->getHeaderLine('Authorization');
        $matched = preg_match(
            '~^AWS4-HMAC-SHA256 Credential=([^/]+)/(\d{8})/([^/]+)/([^/]+)/aws4_request, SignedHeaders=([^,]+), Signature=([0-9a-f]{64})$~',
            $authorization,
            $matches,
        );
        self::assertSame(1, $matched, 'Invalid Authorization header: ' . $authorization);

        self::assertSame($accessKey, $matches[1]);
        self::assertSame($region, $matches[3]);
        self::assertSame('s3', $matches[4]);

        $signedHeaders = explode(';', $matches[5]);
        $canonicalHeaders = '';
        foreach ($signedHeaders as $headerName) {
            $value = preg_replace('/\s+/', ' ', trim($request->getHeaderLine($headerName))) ?? '';
            $canonicalHeaders .= strtolower($headerName) . ':' . $value . "\n";
        }

        $payloadHash = $request->getHeaderLine('x-amz-content-sha256');
        $canonicalRequest = $request->getMethod() . "\n"
            . $request->getUri()->getPath() . "\n"
            . $request->getUri()->getQuery() . "\n"
            . $canonicalHeaders . "\n"
            . $matches[5] . "\n"
            . $payloadHash;

        $date = $request->getHeaderLine('x-amz-date');
        $scope = $matches[2] . '/' . $region . '/' . $matches[4] . '/aws4_request';
        $stringToSign = "AWS4-HMAC-SHA256\n" . $date . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);

        $dateKey = hash_hmac('sha256', $matches[2], 'AWS4' . $secretKey, true);
        $regionKey = hash_hmac('sha256', $region, $dateKey, true);
        $serviceKey = hash_hmac('sha256', $matches[4], $regionKey, true);
        $signingKey = hash_hmac('sha256', 'aws4_request', $serviceKey, true);
        $expectedSignature = hash_hmac('sha256', $stringToSign, $signingKey, false);

        self::assertSame($expectedSignature, $matches[6]);
    }
}
