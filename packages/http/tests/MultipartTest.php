<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;
use Renesans\Http\Multipart\MalformedMultipartException;
use Renesans\Http\Multipart\MultipartLimitExceededException;
use Renesans\Http\Multipart\MultipartParser;
use Renesans\Http\Tests\Support\Http2TestClient;

require_once __DIR__ . '/HttpTestCase.php';
require_once __DIR__ . '/Support/Http2Response.php';
require_once __DIR__ . '/Support/Http2TestClient.php';

final class MultipartTest extends HttpTestCase
{
    private const string BOUNDARY = '----RenesansTestBoundary7MA4YWxkTrZu0gW';

    private function buildPayload(string $boundary, string $binary): string
    {
        return '--' . $boundary . "\r\n"
            . "Content-Disposition: form-data; name=\"title\"\r\n\r\n"
            . "Hello world\r\n"
            . '--' . $boundary . "\r\n"
            . "Content-Disposition: form-data; name=\"tags[]\"\r\n\r\n"
            . "one\r\n"
            . '--' . $boundary . "\r\n"
            . "Content-Disposition: form-data; name=\"tags[]\"\r\n\r\n"
            . "two\r\n"
            . '--' . $boundary . "\r\n"
            . "Content-Disposition: form-data; name=\"meta[key]\"\r\n\r\n"
            . "value\r\n"
            . '--' . $boundary . "\r\n"
            . 'Content-Disposition: form-data; name="files[]"; filename="..\\\\..\\\\evil.bin"' . "\r\n"
            . "Content-Type: application/octet-stream\r\n\r\n"
            . $binary . "\r\n"
            . '--' . $boundary . "\r\n"
            . 'Content-Disposition: form-data; name="files[]"; filename="second.txt"' . "\r\n"
            . "Content-Type: text/plain\r\n\r\n"
            . "second\r\n"
            . '--' . $boundary . "--\r\n";
    }

    private function binaryPayload(string $boundary): string
    {
        return "\x00\x01\x02\xFF\r\n--" . $boundary . "X-not-a-boundary\r\n"
            . "line with --" . $boundary . " inside\r\n\x00binary-tail";
    }

    #[Test]
    public function parserExtractsFieldsNestedNamesMultipleFilesAndBinaryData(): void
    {
        $binary = $this->binaryPayload(self::BOUNDARY);
        $body = $this->buildPayload(self::BOUNDARY, $binary);
        $parser = new MultipartParser();

        $result = $parser->parse('multipart/form-data; boundary=' . self::BOUNDARY, $body);

        $this->assertSame([
            'title' => 'Hello world',
            'tags' => ['one', 'two'],
            'meta' => ['key' => 'value'],
        ], $result->getFields());

        $files = $result->getFiles();
        $this->assertArrayHasKey('files', $files);
        $this->assertIsArray($files['files']);
        $this->assertCount(2, $files['files']);

        $first = $files['files'][0] ?? null;
        $second = $files['files'][1] ?? null;
        $this->assertInstanceOf(UploadedFileInterface::class, $first);
        $this->assertInstanceOf(UploadedFileInterface::class, $second);
        $this->assertSame('evil.bin', $first->getClientFilename());
        $this->assertSame('application/octet-stream', $first->getClientMediaType());
        $this->assertSame(\strlen($binary), $first->getSize());
        $this->assertSame(\UPLOAD_ERR_OK, $first->getError());
        $this->assertSame($binary, $first->getStream()->getContents());
        $this->assertSame('second.txt', $second->getClientFilename());
        $this->assertSame('text/plain', $second->getClientMediaType());
        $this->assertSame('second', $second->getStream()->getContents());
    }

    #[Test]
    public function parserSupportsQuotedBoundaryNestedFileKeysAndExtendedFilename(): void
    {
        $boundary = '----anotherBoundary';
        $body = '--' . $boundary . "\r\n"
            . "Content-Disposition: form-data; name=\"doc[main]\"; filename*=UTF-8''report%20final.txt\r\n"
            . "Content-Type: text/plain\r\n\r\n"
            . "content\r\n"
            . '--' . $boundary . "--\r\n";

        $result = (new MultipartParser())->parse('multipart/form-data; boundary="' . $boundary . '"', $body);
        $files = $result->getFiles();
        $this->assertIsArray($files['doc'] ?? null);
        $file = $files['doc']['main'] ?? null;
        $this->assertInstanceOf(UploadedFileInterface::class, $file);
        $this->assertSame('report final.txt', $file->getClientFilename());
        $this->assertSame('content', $file->getStream()->getContents());
    }

    #[Test]
    public function parserEnforcesLimitsAndValidation(): void
    {
        $body = $this->buildPayload(self::BOUNDARY, 'abc');
        $contentType = 'multipart/form-data; boundary=' . self::BOUNDARY;

        try {
            (new MultipartParser(maxParts: 2))->parse($contentType, $body);
            $this->fail('Expected MultipartLimitExceededException for max parts');
        } catch (MultipartLimitExceededException $error) {
            $this->assertSame(413, $error->getStatusCode());
        }

        try {
            (new MultipartParser(maxPartHeaderBytes: 10))->parse($contentType, $body);
            $this->fail('Expected MultipartLimitExceededException for part headers');
        } catch (MultipartLimitExceededException $error) {
            $this->assertSame(413, $error->getStatusCode());
        }

        try {
            (new MultipartParser(maxFileBytes: 2))->parse($contentType, $body);
            $this->fail('Expected MultipartLimitExceededException for file size');
        } catch (MultipartLimitExceededException $error) {
            $this->assertSame(413, $error->getStatusCode());
        }

        foreach ([
            ['multipart/form-data', $body],
            [$contentType, ''],
            [$contentType, "--" . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"x\"\r\n\r\nv"],
            [$contentType, "--" . self::BOUNDARY . "\r\nContent-Disposition: other; name=\"x\"\r\n\r\nv\r\n--" . self::BOUNDARY . "--\r\n"],
            [$contentType, "--" . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"x\"\r\n\r\nv\r\n--" . self::BOUNDARY . "\r\n"],
            [$contentType, "--" . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"a[\"\r\n\r\nv\r\n--" . self::BOUNDARY . "--\r\n"],
            [$contentType, "--" . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"f\"; filename=\"..\r\n\r\nv\r\n--" . self::BOUNDARY . "--\r\n"],
        ] as [$type, $payload]) {
            try {
                (new MultipartParser())->parse($type, $payload);
                $this->fail('Expected MalformedMultipartException');
            } catch (MalformedMultipartException $error) {
                $this->assertSame(400, $error->getStatusCode());
            }
        }

        foreach ([
            static fn () => new MultipartParser(maxParts: 0),
            static fn () => new MultipartParser(maxPartHeaderBytes: 0),
            static fn () => new MultipartParser(maxFileBytes: -1),
            static fn () => new MultipartParser(maxFieldBytes: -1),
        ] as $case) {
            try {
                $case();
                $this->fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function http1ServerParsesMultipartFieldsAndFiles(): void
    {
        $binary = $this->binaryPayload(self::BOUNDARY);
        $body = $this->buildPayload(self::BOUNDARY, $binary);
        $server = $this->startUploadServer();

        $this->inCoroutine(function () use ($server, $body, $binary): void {
            $response = $this->httpRequest(
                $server,
                'POST',
                '/upload',
                ['Content-Type' => 'multipart/form-data; boundary=' . self::BOUNDARY],
                $body,
            );

            $this->assertSame(200, $response->status);
            $payload = \json_decode($response->body, true, 512, \JSON_THROW_ON_ERROR);
            $this->assertSame([
                'title' => 'Hello world',
                'tags' => ['one', 'two'],
                'meta' => ['key' => 'value'],
            ], $payload['parsedBody']);
            $this->assertSame('evil.bin', $payload['files'][0]['name']);
            $this->assertSame('application/octet-stream', $payload['files'][0]['type']);
            $this->assertSame(\strlen($binary), $payload['files'][0]['size']);
            $this->assertSame(\hash('sha256', $binary), $payload['files'][0]['sha256']);
            $this->assertSame('second.txt', $payload['files'][1]['name']);
            $this->assertSame(\strlen($body), $payload['rawLength']);
        });
    }

    #[Test]
    public function http1ServerSupportsChunkedMultipartAndRejectsMalformedOrOversizedPayloads(): void
    {
        $binary = $this->binaryPayload(self::BOUNDARY);
        $body = $this->buildPayload(self::BOUNDARY, $binary);
        $server = $this->startUploadServer();

        $this->inCoroutine(function () use ($server, $body): void {
            $chunked = \dechex(\strlen($body)) . "\r\n" . $body . "\r\n0\r\n\r\n";
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write(
                "POST /upload HTTP/1.1\r\nHost: $host\r\n"
                . 'Content-Type: multipart/form-data; boundary=' . self::BOUNDARY . "\r\n"
                . "Transfer-Encoding: chunked\r\n\r\n"
                . $chunked,
            );
            $response = $client->readResponse();
            $this->assertSame(200, $response->status);

            $malformed = $this->httpRequest(
                $server,
                'POST',
                '/upload',
                ['Content-Type' => 'multipart/form-data; boundary=' . self::BOUNDARY],
                "--" . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\nbroken",
            );
            $this->assertSame(400, $malformed->status);

            $missingBoundary = $this->httpRequest(
                $server,
                'POST',
                '/upload',
                ['Content-Type' => 'multipart/form-data'],
                'anything',
            );
            $this->assertSame(400, $missingBoundary->status);
        });

        $limited = $this->startUploadServer(new HttpServerOptions(maxBodyBytes: 64));

        $this->inCoroutine(function () use ($limited, $body): void {
            $response = $this->httpRequest(
                $limited,
                'POST',
                '/upload',
                ['Content-Type' => 'multipart/form-data; boundary=' . self::BOUNDARY],
                $body,
            );
            $this->assertSame(413, $response->status);
        });
    }

    #[Test]
    public function http2ServerParsesMultipartAndRejectsMalformedMultipart(): void
    {
        $binary = $this->binaryPayload(self::BOUNDARY);
        $body = $this->buildPayload(self::BOUNDARY, $binary);
        $server = $this->startUploadServer();

        $this->inCoroutine(function () use ($server, $body, $binary): void {
            $transport = $this->connect($server->getAddress());
            $client = new Http2TestClient($transport, $server->getHost() . ':' . $server->getPort());
            $client->open();

            $streamId = $client->nextStreamId();
            $client->sendRequest(
                $streamId,
                'POST',
                '/upload',
                ['content-type' => 'multipart/form-data; boundary=' . self::BOUNDARY],
                $body,
            );
            $response = $client->readResponse($streamId);
            $this->assertSame(200, $response->status);
            $payload = \json_decode($response->body, true, 512, \JSON_THROW_ON_ERROR);
            $this->assertSame('Hello world', $payload['parsedBody']['title']);
            $this->assertSame('evil.bin', $payload['files'][0]['name']);
            $this->assertSame(\hash('sha256', $binary), $payload['files'][0]['sha256']);

            $badId = $client->nextStreamId();
            $client->sendRequest(
                $badId,
                'POST',
                '/upload',
                ['content-type' => 'multipart/form-data; boundary=' . self::BOUNDARY],
                'not a multipart body',
            );
            $bad = $client->readResponse($badId);
            $this->assertSame(400, $bad->status);
        });
    }

    #[Test]
    public function parserParsesSeekableStreamWithoutStringCopies(): void
    {
        $binary = $this->binaryPayload(self::BOUNDARY);
        $body = $this->buildPayload(self::BOUNDARY, $binary);
        $resource = \fopen('php://temp/maxmemory:1048576', 'w+b');
        $this->assertIsResource($resource);
        \fwrite($resource, $body);
        \rewind($resource);

        $result = (new MultipartParser())->parseFromStream(
            'multipart/form-data; boundary=' . self::BOUNDARY,
            new \Renesans\Http\Message\Stream($resource),
        );

        $this->assertSame('Hello world', $result->getFields()['title'] ?? null);
        $files = $result->getFiles();
        $this->assertIsArray($files['files'] ?? null);
        $this->assertSame($binary, $files['files'][0]->getStream()->getContents());
    }

    #[Test]
    public function serverEnforcesMultipartFieldLimitAndUsesErrorPipeline(): void
    {
        $server = $this->startUploadServer(new HttpServerOptions(maxMultipartFieldBytes: 4));
        $server->use(static function (ServerRequestInterface $request, \Psr\Http\Server\RequestHandlerInterface $next): ResponseInterface {
            return $next->handle($request)->withHeader('X-Outer', 'yes');
        });

        $binary = $this->binaryPayload(self::BOUNDARY);
        $body = $this->buildPayload(self::BOUNDARY, $binary);

        $this->inCoroutine(function () use ($server, $body): void {
            $response = $this->httpRequest(
                $server,
                'POST',
                '/upload',
                ['Content-Type' => 'multipart/form-data; boundary=' . self::BOUNDARY],
                $body,
            );
            $this->assertSame(413, $response->status);
            $this->assertSame('application/problem+json', $response->getHeader('Content-Type'));

            $transport = $this->connect($server->getAddress());
            $client = new Http2TestClient($transport, $server->getHost() . ':' . $server->getPort());
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendRequest($streamId, 'POST', '/upload', [
                'content-type' => 'multipart/form-data; boundary=' . self::BOUNDARY,
            ], $body);
            $h2 = $client->readResponse($streamId);
            $this->assertSame(413, $h2->status);
            $this->assertSame('application/problem+json', $h2->getHeader('content-type'));
            $this->assertSame('yes', $h2->getHeader('x-outer'));
        });
    }

    private function startUploadServer(?HttpServerOptions $options = null): HttpServer
    {
        $server = $this->startHttpServer($options);
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $files = [];
            $uploaded = $request->getUploadedFiles()['files'] ?? [];

            if (\is_array($uploaded)) {
                foreach ($uploaded as $file) {
                    if (!$file instanceof UploadedFileInterface) {
                        continue;
                    }

                    $content = $file->getStream()->getContents();

                    $files[] = [
                        'name' => $file->getClientFilename(),
                        'type' => $file->getClientMediaType(),
                        'size' => $file->getSize(),
                        'sha256' => \hash('sha256', $content),
                    ];
                }
            }

            return new Response(200, ['Content-Type' => 'application/json'], \json_encode([
                'parsedBody' => $request->getParsedBody(),
                'files' => $files,
                'rawLength' => \strlen((string) $request->getBody()),
            ], \JSON_THROW_ON_ERROR));
        });

        return $server;
    }
}
