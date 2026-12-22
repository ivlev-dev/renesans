<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\StreamingBody;
use RuntimeException;

use function Renesans\Coroutine\delay;

require_once __DIR__ . '/HttpTestCase.php';

final class StreamingTest extends HttpTestCase
{
    #[Test]
    public function contentLengthRequestIsStreamedInChunksBeforeFullBodyArrives(): void
    {
        $server = $this->startHttpServer();
        $log = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$log): ResponseInterface {
            $body = $request->getBody();
            $chunks = [];

            while (true) {
                $chunk = $body->read(8192);

                if ($chunk === '') {
                    break;
                }

                $chunks[] = $chunk;
                $log[] = $chunk;
            }

            return new Response(200, [], \implode('|', $chunks));
        });

        $this->inCoroutine(function () use ($server, &$log): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write(
                "POST /upload HTTP/1.1\r\n"
                . "Host: $host\r\n"
                . "Content-Length: 10\r\n\r\n"
                . 'hello',
            );
            delay(0.1);
            $this->assertSame(['hello'], $log);
            $client->write('world');
            $response = $client->readResponse();
            $this->assertSame(200, $response->status);
            $this->assertSame('hello|world', $response->body);
            $this->assertSame(['hello', 'world'], $log);
        });
    }

    #[Test]
    public function chunkedRequestIsStreamedInChunksAndTrailersAreConsumed(): void
    {
        $server = $this->startHttpServer();
        $log = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$log): ResponseInterface {
            $body = $request->getBody();
            $chunks = [];

            while (true) {
                $chunk = $body->read(8192);

                if ($chunk === '') {
                    break;
                }

                $chunks[] = $chunk;
                $log[] = $chunk;
            }

            return new Response(200, [], \implode('|', $chunks));
        });

        $this->inCoroutine(function () use ($server, &$log): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write(
                "POST /chunked HTTP/1.1\r\n"
                . "Host: $host\r\n"
                . "Transfer-Encoding: chunked\r\n\r\n"
                . "5\r\nhello\r\n",
            );
            delay(0.1);
            $this->assertSame(['hello'], $log);
            $client->write("6\r\n world\r\n0\r\nX-Trailer: ignored\r\n\r\n");
            $response = $client->readResponse();
            $this->assertSame(200, $response->status);
            $this->assertSame('hello| world', $response->body);
            $this->assertSame(['hello', ' world'], $log);
        });
    }

    #[Test]
    public function largeGeneratorResponseIsStreamedAsChunkedWithoutBuffering(): void
    {
        $server = $this->startHttpServer();
        $events = [];
        $server->setHandler(static function () use (&$events): ResponseInterface {
            $stream = new StreamingBody(static function () use (&$events): \Generator {
                $events[] = 'first';
                yield 'first';
                delay(0.1);
                $events[] = 'second';
                yield 'second';
            });

            return new Response(200, ['Content-Type' => 'text/plain'], $stream);
        });

        $this->inCoroutine(function () use ($server, &$events): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /stream HTTP/1.1\r\nHost: $host\r\n\r\n");
            $head = $client->readUntil("\r\n\r\n");
            $this->assertStringContainsString('HTTP/1.1 200 OK', $head);
            $this->assertStringContainsString('Transfer-Encoding: chunked', $head);
            $this->assertSame("5\r\n", $client->readLine());
            $this->assertSame('first', $client->readBytes(5));
            $this->assertSame("\r\n", $client->readBytes(2));
            $this->assertSame(['first'], $events);
            $this->assertSame("6\r\n", $client->readLine());
            $this->assertSame('second', $client->readBytes(6));
            $this->assertSame("\r\n", $client->readBytes(2));
            $this->assertSame("0\r\n\r\n", $client->readBytes(5));
            $this->assertSame(['first', 'second'], $events);
        });
    }

    #[Test]
    public function resourceCallableAndIteratorBodiesAreSupported(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $path = $request->getUri()->getPath();

            if ($path === '/resource') {
                $resource = \fopen('php://temp', 'w+b');

                if ($resource === false) {
                    throw new RuntimeException('Unable to open temporary stream');
                }

                \fwrite($resource, 'resource-body');
                \rewind($resource);

                return new Response(200, [], $resource);
            }

            if ($path === '/generator') {
                $generator = static function (): \Generator {
                    yield 'gen-';
                    yield 'one';
                    yield 'two';
                };

                return new Response(200, [], new StreamingBody($generator()));
            }

            return new Response(200, [], new StreamingBody(static fn (): string => 'callable-body'));
        });

        $this->inCoroutine(function () use ($server): void {
            $resource = $this->httpRequest($server, 'GET', '/resource');
            $this->assertSame(200, $resource->status);
            $this->assertSame('resource-body', $resource->body);
            $this->assertSame('13', $resource->getHeader('Content-Length'));

            $generator = $this->httpRequest($server, 'GET', '/generator');
            $this->assertSame(200, $generator->status);
            $this->assertSame('gen-onetwo', $generator->body);
            $this->assertSame('chunked', \strtolower((string) $generator->getHeader('Transfer-Encoding')));

            $callable = $this->httpRequest($server, 'GET', '/callable');
            $this->assertSame(200, $callable->status);
            $this->assertSame('callable-body', $callable->body);
        });
    }

    #[Test]
    public function headDoesNotConsumeStreamingResponseBody(): void
    {
        $server = $this->startHttpServer();
        $events = [];
        $server->setHandler(static function () use (&$events): ResponseInterface {
            return new Response(200, [], new StreamingBody(static function () use (&$events): \Generator {
                $events[] = 'started';
                yield 'body';
            }));
        });

        $this->inCoroutine(function () use ($server, &$events): void {
            $response = $this->httpRequest($server, 'HEAD', '/head');
            $this->assertSame(200, $response->status);
            $this->assertSame('', $response->body);
            $this->assertSame([], $events);
        });
    }

    #[Test]
    public function streamingResponseReadErrorClosesConnectionWithoutTerminatingChunk(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (): ResponseInterface {
            return new Response(200, [], new StreamingBody(static function (): \Generator {
                yield 'partial';

                throw new RuntimeException('stream failed');
            }));
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /stream HTTP/1.1\r\nHost: $host\r\n\r\n");
            $head = $client->readUntil("\r\n\r\n");
            $this->assertStringContainsString('HTTP/1.1 200 OK', $head);
            $this->assertSame("7\r\n", $client->readLine());
            $this->assertSame('partial', $client->readBytes(7));
            $this->assertSame("\r\n", $client->readBytes(2));
            $this->assertSame('', $client->readUntilEof());
            $this->waitFor(static fn (): bool => $server->getConnectionCount() === 0);
        });
    }

    #[Test]
    public function abortedRequestBodyEndsHandlerAndClosesConnection(): void
    {
        $server = $this->startHttpServer();
        $captured = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$captured): ResponseInterface {
            try {
                (string) $request->getBody();
                $captured['error'] = null;
            } catch (\Throwable $error) {
                $captured['error'] = $error->getMessage();
            }

            return new Response(400, [], 'aborted');
        });

        $this->inCoroutine(function () use ($server, &$captured): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write(
                "POST /abort HTTP/1.1\r\nHost: $host\r\nContent-Length: 10\r\n\r\nabc",
            );
            delay(0.1);
            $client->close();
            $this->waitFor(static function () use ($server, &$captured): bool {
                return isset($captured['error']) && $server->getConnectionCount() === 0;
            });
        });

        $this->assertIsString($captured['error']);
        $this->assertNotSame('', $captured['error']);
    }
}
