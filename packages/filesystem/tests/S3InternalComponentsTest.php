<?php

declare(strict_types=1);

namespace Renesans\Filesystem\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Filesystem\Exception\InvalidConfigurationException;
use Renesans\Filesystem\Exception\S3Exception;
use Renesans\Filesystem\S3\Internal\S3BatchDeleter;
use Renesans\Filesystem\S3\Internal\S3ErrorMapper;
use Renesans\Filesystem\S3\Internal\S3ObjectHeaders;
use Renesans\Filesystem\S3\Internal\S3PathResolver;
use Renesans\Filesystem\S3\Internal\S3RequestSender;
use Renesans\Filesystem\S3\Internal\S3XmlParser;
use Renesans\Filesystem\S3\S3Options;
use Renesans\Filesystem\S3\SigV4Signer;
use Renesans\Filesystem\Tests\Support\FakeHttpClient;
use Renesans\Filesystem\Visibility;
use Renesans\Http\Message\Response;
use RuntimeException;

final class S3InternalComponentsTest extends TestCase
{
    private const NOW = 1_700_000_000;

    public function testPathResolverSupportsVirtualHostPrefixAndEndpointPath(): void
    {
        $virtualHost = new S3PathResolver(new S3Options(
            bucket: 'my-bucket',
            accessKey: 'AKID',
            secretKey: 'SECRET',
            endpoint: 'https://s3.example.com',
            pathStyle: false,
            prefix: 'base/',
        ));

        self::assertSame('https', $virtualHost->scheme());
        self::assertSame('my-bucket.s3.example.com', $virtualHost->hostHeader());
        self::assertSame('base', $virtualHost->prefix());
        self::assertSame('base/file.txt', $virtualHost->objectKey('file.txt'));
        self::assertSame('/', $virtualHost->bucketRawPath());
        self::assertSame('/base/file.txt', $virtualHost->rawPath($virtualHost->objectKey('file.txt')));
        self::assertSame('https://my-bucket.s3.example.com/base/file.txt', $virtualHost->absoluteUrl('/base/file.txt'));
        self::assertSame('file.txt', $virtualHost->storagePathFromKey('base/file.txt'));
        self::assertNull($virtualHost->storagePathFromKey('other/file.txt'));
        self::assertNull($virtualHost->storagePathFromKey('base/../escape'));

        $pathStyle = new S3PathResolver(new S3Options(
            bucket: 'my-bucket',
            accessKey: 'AKID',
            secretKey: 'SECRET',
            endpoint: 'http://localhost:9000/edge',
            pathStyle: true,
            allowInsecureHttp: true,
        ));

        self::assertSame('localhost:9000', $pathStyle->hostHeader());
        self::assertSame('/edge/my-bucket', $pathStyle->bucketRawPath());
        self::assertSame('/edge/my-bucket/a/b.txt', $pathStyle->rawPath('a/b.txt'));
        self::assertSame('file.txt', $pathStyle->objectKey('file.txt'));

        $public = new S3PathResolver(new S3Options(
            bucket: 'my-bucket',
            accessKey: 'AKID',
            secretKey: 'SECRET',
            endpoint: 'https://s3.example.com',
            publicBaseUrl: 'https://cdn.example.com/',
        ));
        self::assertSame('https://cdn.example.com', $public->publicBaseUrl());
        self::assertSame('https://cdn.example.com/a/b%20c.txt', $public->publicUrlForKey('a/b c.txt'));
    }

    public function testRequestSenderSignsAndPresignsRequests(): void
    {
        $client = new FakeHttpClient(static fn (RequestInterface $request): ResponseInterface => new Response(200));
        $paths = new S3PathResolver($this->options());
        $sender = new S3RequestSender(
            $client,
            new SigV4Signer('AKID', 'SECRET', 'eu-central-1', 'TOKEN'),
            $paths,
            static fn (): int => self::NOW,
        );

        $response = $sender->send('PUT', $paths->rawPath('file.txt'), ['x-id' => 'PutObject'], ['content-type' => 'text/plain'], 'hi');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::NOW, $sender->now());
        $request = $client->lastRequest();
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('http://localhost:9000/test-bucket/file.txt?x-id=PutObject', (string) $request->getUri());
        self::assertSame(hash('sha256', 'hi'), $request->getHeaderLine('x-amz-content-sha256'));
        self::assertSame('TOKEN', $request->getHeaderLine('x-amz-security-token'));
        self::assertStringContainsString('Credential=AKID/20231114/eu-central-1/s3/aws4_request', $request->getHeaderLine('Authorization'));

        $query = $sender->presignGet('/test-bucket/file.txt', self::NOW, 60);
        self::assertStringContainsString('X-Amz-Algorithm=AWS4-HMAC-SHA256', $query);
        self::assertStringContainsString('X-Amz-Expires=60', $query);
        self::assertStringContainsString('X-Amz-Signature=', $query);
    }

    public function testRequestSenderWrapsClientException(): void
    {
        $client = new FakeHttpClient(static function (): ResponseInterface {
            throw new class ('offline') extends RuntimeException implements ClientExceptionInterface {
            };
        });
        $paths = new S3PathResolver($this->options());
        $sender = new S3RequestSender($client, new SigV4Signer('AKID', 'SECRET', 'us-east-1'), $paths, static fn (): int => self::NOW);

        try {
            $sender->send('GET', $paths->rawPath('a.txt'), [], [], null);
            self::fail('Expected S3Exception');
        } catch (S3Exception $exception) {
            self::assertSame(0, $exception->statusCode());
            self::assertStringContainsString('offline', $exception->getMessage());
            self::assertNotNull($exception->getPrevious());
        }
    }

    public function testXmlParserHandlesFastAndDomPaths(): void
    {
        $parser = new S3XmlParser();

        $fastList = $parser->parseListPage(
            '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            . '<Contents><Key>a &amp; b.txt</Key><LastModified>2023-11-14T22:13:20.000Z</LastModified><Size>5</Size></Contents>'
            . '<CommonPrefixes><Prefix>docs/</Prefix></CommonPrefixes>'
            . '<IsTruncated>true</IsTruncated><NextContinuationToken>tok</NextContinuationToken>'
            . '</ListBucketResult>',
        );
        self::assertSame('a & b.txt', $fastList['entries'][0]['key']);
        self::assertSame(5, $fastList['entries'][0]['size']);
        self::assertSame(strtotime('2023-11-14T22:13:20Z'), $fastList['entries'][0]['lastModified']);
        self::assertSame(['docs/'], $fastList['commonPrefixes']);
        self::assertTrue($fastList['truncated']);
        self::assertSame('tok', $fastList['nextToken']);

        $domList = $parser->parseListPage(
            '<?xml version="1.0"?><s3:ListBucketResult xmlns:s3="urn:s3">'
            . '<!-- comment forces DOM path -->'
            . '<s3:Contents><s3:Key><![CDATA[a.txt]]></s3:Key><s3:Size>2</s3:Size></s3:Contents>'
            . '<s3:IsTruncated>false</s3:IsTruncated></s3:ListBucketResult>',
        );
        self::assertSame('a.txt', $domList['entries'][0]['key']);
        self::assertFalse($domList['truncated']);

        $error = $parser->parseErrorXml('<Error><Code>AccessDenied</Code><Message>Denied &amp; gone</Message><RequestId>R1</RequestId></Error>');
        self::assertSame(['code' => 'AccessDenied', 'message' => 'Denied & gone', 'requestId' => 'R1'], $error);

        $deleteResult = $parser->parseErrorXml(
            '<DeleteResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            . '<Error><Key>a</Key><Code>NoSuchKey</Code><Message>Missing</Message><RequestId>R2</RequestId></Error></DeleteResult>',
        );
        self::assertSame(['code' => 'NoSuchKey', 'message' => 'Missing', 'requestId' => 'R2'], $deleteResult);

        $nested = $parser->parseErrorXml('<ErrorResponse><RequestId>ROOT</RequestId><Error><Code>SlowDown</Code></Error></ErrorResponse>');
        self::assertSame(['code' => 'SlowDown', 'message' => null, 'requestId' => 'ROOT'], $nested);

        self::assertSame(['code' => null, 'message' => null, 'requestId' => null], $parser->parseErrorXml('<Error><Code>Broken'));
        self::assertSame(['code' => null, 'message' => null, 'requestId' => null], $parser->parseErrorXml('   '));
        self::assertSame('', S3XmlParser::simpleXmlBody('<?xml version="1.0"?>  ') ?? '');
    }

    public function testXmlParserRejectsEmptyListDocument(): void
    {
        $this->expectException(S3Exception::class);
        (new S3XmlParser())->parseListPage('<?xml version="1.0"?>');
    }

    public function testErrorMapperMapsStatusesAndBodies(): void
    {
        $mapper = new S3ErrorMapper(new S3XmlParser());

        $mapper->assertSuccessful(new Response(204));

        $mapper->assertBodyHasNoErrors(new Response(200), 'S3 copy failed');
        $mapper->assertBodyHasNoErrors(new Response(200, [], '   '), 'S3 copy failed');

        try {
            $mapper->assertBodyHasNoErrors(
                new Response(200, [], '<Error><Code>InternalError</Code><Message>oops</Message><RequestId>R3</RequestId></Error>'),
                'S3 copy failed',
            );
            self::fail('Expected S3Exception');
        } catch (S3Exception $exception) {
            self::assertSame(200, $exception->statusCode());
            self::assertSame('InternalError', $exception->errorCode());
            self::assertSame('R3', $exception->requestId());
            self::assertSame('S3 copy failed InternalError: oops', $exception->getMessage());
        }

        try {
            $mapper->throwS3Error(new Response(503), '');
            self::fail('Expected S3Exception');
        } catch (S3Exception $exception) {
            self::assertSame(503, $exception->statusCode());
            self::assertSame('S3 request failed with status 503', $exception->getMessage());
        }
    }

    public function testObjectHeadersBuildAndValidateOptions(): void
    {
        $headers = new S3ObjectHeaders($this->options(['defaultAcl' => 'private']));

        self::assertSame(
            [
                'content-type' => 'text/plain',
                'x-amz-acl' => 'public-read',
                'x-amz-meta-author' => 'John',
            ],
            $headers->build([
                'mimeType' => 'text/plain',
                'visibility' => Visibility::Public,
                'metadata' => ['Author' => 'John'],
            ]),
        );
        self::assertSame(['x-amz-acl' => 'private'], $headers->build([]));
        self::assertSame(['x-amz-acl' => 'authenticated-read'], $headers->build(['acl' => 'authenticated-read']));
        self::assertSame(['x-amz-acl' => 'private'], $headers->build(['visibility' => 'private']));

        foreach (
            [
                ['metadata' => 'bad'],
                ['metadata' => ['bad key' => 'v']],
                ['metadata' => ['key' => ['array']]],
                ['acl' => ''],
                ['visibility' => 'invalid'],
            ] as $options
        ) {
            try {
                $headers->build($options);
                self::fail('Expected InvalidConfigurationException for ' . json_encode($options));
            } catch (InvalidConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testBatchDeleterSplitsRequestsIntoChunks(): void
    {
        $client = new FakeHttpClient(static fn (): ResponseInterface => new Response(200, [], '<DeleteResult/>'));
        $paths = new S3PathResolver($this->options());
        $sender = new S3RequestSender($client, new SigV4Signer('AKID', 'SECRET', 'us-east-1'), $paths, static fn (): int => self::NOW);
        $deleter = new S3BatchDeleter($sender, $paths, new S3ErrorMapper(new S3XmlParser()));

        $keys = [];
        for ($index = 0; $index < 1001; $index++) {
            $keys[] = 'docs/' . $index . '.txt';
        }

        $deleter->deleteObjects($keys);

        self::assertCount(2, $client->requests);
        $first = $client->requests[0];
        self::assertSame('POST', $first->getMethod());
        self::assertStringContainsString('<Quiet>true</Quiet>', (string) $first->getBody());
        self::assertSame(base64_encode(md5((string) $first->getBody(), true)), $first->getHeaderLine('Content-MD5'));
        self::assertStringContainsString('<Key>docs/0.txt</Key>', (string) $first->getBody());
        self::assertStringContainsString('<Key>docs/1000.txt</Key>', (string) $client->requests[1]->getBody());
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function options(array $overrides = []): S3Options
    {
        return new S3Options(
            bucket: 'test-bucket',
            accessKey: 'AKID',
            secretKey: 'SECRET',
            region: 'us-east-1',
            endpoint: 'http://localhost:9000',
            pathStyle: true,
            allowInsecureHttp: true,
            defaultAcl: $overrides['defaultAcl'] ?? '',
        );
    }
}
