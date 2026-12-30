<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;

use function Renesans\Coroutine\delay;

require_once __DIR__ . '/HttpTestCase.php';

final class ProtocolParsingTest extends HttpTestCase
{
    private function createEchoServer(?HttpServerOptions $options = null): HttpServer
    {
        $server = $this->startHttpServer($options);
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $body = (string) $request->getBody();
            $payload = [
                'method' => $request->getMethod(),
                'uri' => (string) $request->getUri(),
                'path' => $request->getUri()->getPath(),
                'query' => $request->getUri()->getQuery(),
                'host' => $request->getUri()->getHost(),
                'port' => $request->getUri()->getPort(),
                'protocol' => $request->getProtocolVersion(),
                'headers' => $request->getHeaders(),
                'body' => $body,
                'cookies' => $request->getCookieParams(),
                'queryParams' => $request->getQueryParams(),
                'parsedBody' => $request->getParsedBody(),
                'serverParams' => $request->getServerParams(),
            ];

            return new Response(200, ['Content-Type' => 'application/json'], \json_encode($payload, \JSON_THROW_ON_ERROR));
        });

        return $server;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(TestResponse $response): array
    {
        $decoded = \json_decode($response->body, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    #[Test]
    public function simpleGetParsesRequestAndBuildsServerRequest(): void
    {
        $server = $this->createEchoServer();

        $result = $this->inCoroutine(function () use ($server): array {
            $client = $this->connect($server->getAddress());
            $client->write(
                "GET /hello?x=1&y=two HTTP/1.1\r\n"
                . "Host: example.com:8080\r\n"
                . "X-Test: one\r\n"
                . "X-Multi: first\r\n"
                . "X-Multi: second\r\n"
                . "X-Empty:\r\n"
                . "\r\n",
            );

            return [$client, $client->readResponse(), $server];
        });

        [$client, $response, $server] = $result;
        $this->assertSame('HTTP/1.1', $response->protocolVersion);
        $this->assertSame(200, $response->status);
        $this->assertSame('OK', $response->reason);
        $this->assertNotNull($response->getHeader('Content-Length'));
        $this->assertSame((string) \strlen($response->body), $response->getHeader('Content-Length'));
        $this->assertNotNull($response->getHeader('Date'));
        $this->assertStringEndsWith(' GMT', (string) $response->getHeader('Date'));

        $payload = $this->json($response);
        $this->assertSame('GET', $payload['method']);
        $this->assertSame('/hello', $payload['path']);
        $this->assertSame('x=1&y=two', $payload['query']);
        $this->assertSame('example.com', $payload['host']);
        $this->assertSame(8080, $payload['port']);
        $this->assertSame('1.1', $payload['protocol']);
        $this->assertSame(['one'], $payload['headers']['X-Test']);
        $this->assertSame(['first', 'second'], $payload['headers']['X-Multi']);
        $this->assertSame([''], $payload['headers']['X-Empty']);
        $this->assertSame('/hello?x=1&y=two', $payload['serverParams']['REQUEST_URI']);
        $this->assertSame('GET', $payload['serverParams']['REQUEST_METHOD']);
        $this->assertSame('HTTP/1.1', $payload['serverParams']['SERVER_PROTOCOL']);
        $this->assertSame('127.0.0.1', $payload['serverParams']['REMOTE_ADDR']);
        $this->assertIsInt($payload['serverParams']['REMOTE_PORT']);
        $this->assertGreaterThan(0, $payload['serverParams']['REMOTE_PORT']);
        $this->assertSame('127.0.0.1', $payload['serverParams']['SERVER_ADDR']);
        $this->assertSame($server->getPort(), $payload['serverParams']['SERVER_PORT']);
        $this->assertIsFloat($payload['serverParams']['REQUEST_TIME_FLOAT']);
        $this->assertSame(['x' => '1', 'y' => 'two'], $payload['queryParams']);
    }

    #[Test]
    public function absoluteFormAndAsteriskTargetsAreSupported(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $client->write(
                "GET http://example.test/abs/path?q=1 HTTP/1.1\r\n"
                . "Host: example.test\r\n\r\n",
            );
            $response = $client->readResponse();
            $this->assertSame(200, $response->status);
            $payload = $this->json($response);
            $this->assertSame('/abs/path', $payload['path']);
            $this->assertSame('q=1', $payload['query']);
            $this->assertSame('example.test', $payload['host']);
            $this->assertSame('/abs/path?q=1', $payload['serverParams']['REQUEST_URI']);

            $options = $this->connect($server->getAddress());
            $options->write("OPTIONS * HTTP/1.1\r\nHost: example.test\r\n\r\n");
            $asterisk = $options->readResponse();
            $this->assertSame(200, $asterisk->status);
            $parseAsterisk = $this->json($asterisk);
            $this->assertSame('*', $parseAsterisk['path']);
            $this->assertSame('*', $parseAsterisk['serverParams']['REQUEST_URI']);
        });
    }

    #[Test]
    public function absoluteFormHostMismatchIsRejected(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            foreach ([
                "GET http://tenant-a.example/path HTTP/1.1\r\nHost: tenant-b.example\r\n\r\n",
                "GET http://tenant-a.example:8080/path HTTP/1.1\r\nHost: tenant-a.example\r\n\r\n",
                "GET http://user@tenant-a.example/path HTTP/1.1\r\nHost: tenant-a.example\r\n\r\n",
                "GET http://tenant{bad}.example/path HTTP/1.1\r\nHost: tenant{bad}.example\r\n\r\n",
            ] as $raw) {
                $client = $this->connect($server->getAddress());
                $client->write($raw);
                $response = $client->readResponse();
                $this->assertSame(400, $response->status, $raw);
                $this->assertSame('close', \strtolower((string) $response->getHeader('Connection')));
            }

            $client = $this->connect($server->getAddress());
            $client->write("GET http://tenant-a.example:80/path HTTP/1.1\r\nHost: tenant-a.example\r\n\r\n");
            $response = $client->readResponse();
            $this->assertSame(200, $response->status);
            $this->assertSame('tenant-a.example', $this->json($response)['host']);
        });
    }

    #[Test]
    public function http10WithoutHostUsesLocalAddressAndClosesByDefault(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $client->write("GET /old HTTP/1.0\r\n\r\n");
            $response = $client->readResponse();
            $this->assertSame(200, $response->status);
            $this->assertSame('HTTP/1.0', $response->protocolVersion);
            $this->assertSame('close', \strtolower((string) $response->getHeader('Connection')));
            $payload = $this->json($response);
            $this->assertSame('1.0', $payload['protocol']);
            $this->assertSame('127.0.0.1', $payload['host']);
            $this->assertSame($server->getPort(), $payload['port']);
            $this->assertSame('', $client->readUntilEof());
        });
    }

    #[Test]
    public function http10KeepAliveAllowsSecondRequestOnSameConnection(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $client->write("GET /first HTTP/1.0\r\nConnection: keep-alive\r\n\r\n");
            $first = $client->readResponse();
            $this->assertSame(200, $first->status);
            $this->assertSame('HTTP/1.0', $first->protocolVersion);
            $this->assertSame('keep-alive', \strtolower((string) $first->getHeader('Connection')));
            $this->assertSame('/first', $this->json($first)['path']);

            $client->write("GET /second HTTP/1.0\r\nConnection: keep-alive\r\n\r\n");
            $second = $client->readResponse();
            $this->assertSame(200, $second->status);
            $this->assertSame('HTTP/1.0', $second->protocolVersion);
            $this->assertSame('/second', $this->json($second)['path']);
        });
    }

    #[Test]
    public function keepAliveServesMultipleRequestsOnOneConnection(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();

            for ($index = 0; $index < 3; $index++) {
                $client->write("GET /item/$index HTTP/1.1\r\nHost: $host\r\n\r\n");
                $response = $client->readResponse();
                $this->assertSame(200, $response->status);
                $this->assertSame('/item/' . $index, $this->json($response)['path']);
                $this->assertFalse($response->hasHeader('Connection'));
            }
        });
    }

    #[Test]
    public function pipelinedRequestsAreAnsweredInOrder(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write(
                "GET /first HTTP/1.1\r\nHost: $host\r\n\r\n"
                . "GET /second?x=1 HTTP/1.1\r\nHost: $host\r\n\r\n",
            );

            $first = $client->readResponse();
            $second = $client->readResponse();
            $this->assertSame('/first', $this->json($first)['path']);
            $this->assertSame('/second', $this->json($second)['path']);
            $this->assertSame('x=1', $this->json($second)['query']);
        });
    }

    #[Test]
    public function contentLengthBodyIsReadAndFormBodyIsParsed(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $body = 'name=John+Doe&tags[]=x&tags[]=y';
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write(
                "POST /form HTTP/1.1\r\n"
                . "Host: $host\r\n"
                . "Content-Type: application/x-www-form-urlencoded; charset=UTF-8\r\n"
                . "Cookie: a=b; c=hello%20world; empty=; d=e=f\r\n"
                . 'Content-Length: ' . \strlen($body) . "\r\n\r\n"
                . $body,
            );

            $response = $client->readResponse();
            $this->assertSame(200, $response->status);
            $payload = $this->json($response);
            $this->assertSame($body, $payload['body']);
            $this->assertSame('John Doe', $payload['parsedBody']['name']);
            $this->assertSame(['x', 'y'], $payload['parsedBody']['tags']);
            $this->assertSame([
                'a' => 'b',
                'c' => 'hello world',
                'empty' => '',
                'd' => 'e=f',
            ], $payload['cookies']);
        });
    }

    #[Test]
    public function duplicateEqualContentLengthIsAccepted(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write(
                "POST / HTTP/1.1\r\nHost: $host\r\nContent-Length: 5\r\nContent-Length: 5\r\n\r\nhello",
            );
            $response = $client->readResponse();
            $this->assertSame(200, $response->status);
            $this->assertSame('hello', $this->json($response)['body']);
        });
    }

    #[Test]
    public function chunkedBodyWithExtensionsTrailersAndFragmentedWritesIsDecoded(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $raw = "POST /upload HTTP/1.1\r\n"
                . "Host: $host\r\n"
                . "Transfer-Encoding: chunked\r\n\r\n"
                . "5;ext=value\r\nhello\r\n"
                . "6;another=\"x\"\r\n world\r\n"
                . "0\r\nX-Trailer: ignored\r\nAnother: 1\r\n\r\n";

            foreach (\str_split($raw, 7) as $chunk) {
                $client->write($chunk);
                delay(0.0005);
            }

            $response = $client->readResponse();
            $this->assertSame(200, $response->status);
            $this->assertSame('hello world', $this->json($response)['body']);
        });
    }

    #[Test]
    public function expect100ContinueSendsInterimResponseBeforeBody(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write(
                "POST /continue HTTP/1.1\r\n"
                . "Host: $host\r\n"
                . "Expect: 100-continue\r\n"
                . "Content-Length: 5\r\n\r\n",
            );
            $interim = $client->readResponse();
            $this->assertSame(100, $interim->status);
            $this->assertSame('Continue', $interim->reason);
            $this->assertSame('', $interim->body);

            $client->write('hello');
            $final = $client->readResponse();
            $this->assertSame(200, $final->status);
            $this->assertSame('hello', $this->json($final)['body']);
        });
    }

    #[Test]
    public function expect100ContinueIsNotSentWhenBodyExceedsLimit(): void
    {
        $server = $this->createEchoServer(new HttpServerOptions(maxBodyBytes: 4));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write(
                "POST /big HTTP/1.1\r\n"
                . "Host: $host\r\n"
                . "Expect: 100-continue\r\n"
                . "Content-Length: 5\r\n\r\n",
            );
            $response = $client->readResponse();
            $this->assertSame(413, $response->status);
            $this->assertSame('close', \strtolower((string) $response->getHeader('Connection')));
        });
    }

    #[Test]
    public function expect100ContinueWithoutBodyGetsFinalResponse(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest(
                $server,
                'GET',
                '/no-body',
                ['Expect' => '100-continue'],
            );
            $this->assertSame(200, $response->status);
        });
    }

    #[Test]
    public function contentLengthExceedingLimitReturns413WithoutReadingBody(): void
    {
        $server = $this->createEchoServer(new HttpServerOptions(maxBodyBytes: 4));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write(
                "POST /big HTTP/1.1\r\nHost: $host\r\nContent-Length: 5\r\n\r\nhello",
            );
            $response = $client->readResponse();
            $this->assertSame(413, $response->status);
            $this->assertSame('close', \strtolower((string) $response->getHeader('Connection')));
            $this->assertSame('application/problem+json', $response->getHeader('Content-Type'));
            $payload = $this->json($response);
            $this->assertSame(413, $payload['status']);
            $this->assertSame('Content Too Large', $payload['detail']);
        });
    }

    #[Test]
    public function chunkedExceedingLimitReturns413(): void
    {
        $server = $this->createEchoServer(new HttpServerOptions(maxBodyBytes: 4));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write(
                "POST /big HTTP/1.1\r\nHost: $host\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhello\r\n0\r\n\r\n",
            );
            $response = $client->readResponse();
            $this->assertSame(413, $response->status);
            $this->assertSame('close', \strtolower((string) $response->getHeader('Connection')));
        });
    }

    #[Test]
    public function requestLineTooLongReturns414(): void
    {
        $server = $this->createEchoServer(new HttpServerOptions(maxRequestLineBytes: 32));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $client->write("GET /" . \str_repeat('a', 100) . " HTTP/1.1\r\nHost: x\r\n\r\n");
            $response = $client->readResponse();
            $this->assertSame(414, $response->status);
            $this->assertSame('close', \strtolower((string) $response->getHeader('Connection')));
        });
    }

    #[Test]
    public function oversizedHeadersBySizeReturn431(): void
    {
        $server = $this->createEchoServer(new HttpServerOptions(maxHeaderBytes: 64));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $client->write(
                "GET / HTTP/1.1\r\nHost: x\r\nX-Large: " . \str_repeat('a', 100) . "\r\n\r\n",
            );
            $response = $client->readResponse();
            $this->assertSame(431, $response->status);
            $this->assertSame('close', \strtolower((string) $response->getHeader('Connection')));
        });
    }

    #[Test]
    public function tooManyHeadersReturn431(): void
    {
        $server = $this->createEchoServer(new HttpServerOptions(maxHeaderCount: 3));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $client->write(
                "GET / HTTP/1.1\r\nHost: x\r\nX-1: a\r\nX-2: b\r\nX-3: c\r\n\r\n",
            );
            $response = $client->readResponse();
            $this->assertSame(431, $response->status);
        });
    }

    #[Test]
    public function unknownTransferEncodingReturns501(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            foreach (['gzip', 'gzip, chunked', 'chunked, gzip'] as $encoding) {
                $client = $this->connect($server->getAddress());
                $client->write(
                    "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: $encoding\r\n\r\n",
                );
                $response = $client->readResponse();
                $this->assertSame(501, $response->status, $encoding);
            }
        });
    }

    #[Test]
    public function http2VersionReturns505(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/', [], '', 'HTTP/2.0');
            $this->assertSame(505, $response->status);
            $this->assertSame('close', \strtolower((string) $response->getHeader('Connection')));
        });
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedRequestsProvider(): iterable
    {
        yield 'garbage request line' => ["GARBAGE\r\n\r\n"];
        yield 'missing request target' => ["GET  HTTP/1.1\r\nHost: x\r\n\r\n"];
        yield 'invalid version format' => ["GET / HTTP/X.Y\r\nHost: x\r\n\r\n"];
        yield 'invalid target' => ["GET relative HTTP/1.1\r\nHost: x\r\n\r\n"];
        yield 'asterisk non options' => ["GET * HTTP/1.1\r\nHost: x\r\n\r\n"];
        yield 'header without colon' => ["GET / HTTP/1.1\r\nHost: x\r\nBroken\r\n\r\n"];
        yield 'space before colon' => ["GET / HTTP/1.1\r\nHost: x\r\nBad : value\r\n\r\n"];
        yield 'obs fold' => ["GET / HTTP/1.1\r\nHost: x\r\nX-A: one\r\n two\r\n\r\n"];
        yield 'missing host 1.1' => ["GET / HTTP/1.1\r\nX-A: one\r\n\r\n"];
        yield 'conflicting host' => ["GET / HTTP/1.1\r\nHost: a\r\nHost: b\r\n\r\n"];
        yield 'invalid header name' => ["GET / HTTP/1.1\r\nHost: x\r\nBad Name: v\r\n\r\n"];
        yield 'null in header value' => ["GET / HTTP/1.1\r\nHost: x\r\nX-A: a\x00b\r\n\r\n"];
        yield 'invalid content length text' => ["POST / HTTP/1.1\r\nHost: x\r\nContent-Length: abc\r\n\r\n"];
        yield 'negative content length' => ["POST / HTTP/1.1\r\nHost: x\r\nContent-Length: -1\r\n\r\n"];
        yield 'conflicting content length' => ["POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 5\r\nContent-Length: 6\r\n\r\n"];
        yield 'content length and transfer encoding' => ["POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 0\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n"];
        yield 'http 1.0 transfer encoding' => ["POST / HTTP/1.0\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n"];
        yield 'invalid chunk size' => ["POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\nZZ\r\n"];
        yield 'missing chunk terminator' => ["POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n1\r\naXX"];
    }

    #[Test]
    #[DataProvider('malformedRequestsProvider')]
    public function malformedRequestsReturn400(string $raw): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server, $raw): void {
            $client = $this->connect($server->getAddress());
            $client->write($raw);
            $response = $client->readResponse();
            $this->assertSame(400, $response->status);
            $this->assertSame('application/problem+json', $response->getHeader('Content-Type'));
            $this->assertSame('close', \strtolower((string) $response->getHeader('Connection')));
            $payload = $this->json($response);
            $this->assertSame(400, $payload['status']);
            $this->assertStringNotContainsString('Stack trace', $response->body);
        });
    }

    #[Test]
    public function closingUnreadRequestBodyClosesConnectionInsteadOfReusingIt(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $request->getBody()->close();

            return new Response(200, ['Content-Type' => 'text/plain'], 'ok');
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $client->write(
                "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 5\r\n\r\nhello"
                . "GET / HTTP/1.1\r\nHost: x\r\n\r\n",
            );
            $response = $client->readResponse();
            $this->assertSame(200, $response->status);
            $this->assertSame('ok', $response->body);
            $this->assertSame('', $client->readUntilEof());
        });
    }

    #[Test]
    public function connectionCloseClosesAfterResponse(): void
    {
        $server = $this->createEchoServer();

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /close HTTP/1.1\r\nHost: $host\r\nConnection: close\r\n\r\n");
            $response = $client->readResponse();
            $this->assertSame(200, $response->status);
            $this->assertSame('close', \strtolower((string) $response->getHeader('Connection')));
            $this->assertSame('', $client->readUntilEof());
        });
    }

    #[Test]
    public function keepAliveTimeoutClosesIdleConnectionWithoutResponse(): void
    {
        $server = $this->createEchoServer(new HttpServerOptions(keepAliveTimeout: 0.05));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /first HTTP/1.1\r\nHost: $host\r\n\r\n");
            $response = $client->readResponse();
            $this->assertSame(200, $response->status);

            delay(0.15);
            $this->assertSame('', $client->readUntilEof());
            $this->assertSame(0, $server->getConnectionCount());
        });
    }
}
