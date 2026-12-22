<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;
use Renesans\Server\ServerOptions;

use function Renesans\Coroutine\delay;

require_once __DIR__ . '/HttpTestCase.php';

final class SlowlorisTest extends HttpTestCase
{
    #[Test]
    public function validRequestWorksWithinConfiguredDeadlines(): void
    {
        $server = $this->startHttpServer(new HttpServerOptions(
            keepAliveTimeout: 0.5,
            requestHeaderTimeout: 0.5,
            requestBodyTimeout: 0.5,
        ));
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            return new Response(200, ['Content-Type' => 'text/plain'], (string) $request->getBody());
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("POST /ok HTTP/1.1\r\nHost: $host\r\nContent-Length: 5\r\n\r\nhello");
            $first = $client->readResponse();
            $this->assertSame(200, $first->status);
            $this->assertSame('hello', $first->body);

            $client->write("POST /ok HTTP/1.1\r\nHost: $host\r\nContent-Length: 5\r\n\r\nworld");
            $second = $client->readResponse();
            $this->assertSame(200, $second->status);
            $this->assertSame('world', $second->body);
        });
    }

    #[Test]
    public function partialRequestLineClosesAfterHeaderTimeout(): void
    {
        $called = false;
        $server = $this->startHttpServer(new HttpServerOptions(
            requestHeaderTimeout: 0.05,
            requestBodyTimeout: 0.05,
        ));
        $server->setHandler(static function () use (&$called): ResponseInterface {
            $called = true;

            return new Response(200, [], 'unexpected');
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $client->write('GET / HTTP/1.1');
            delay(0.15);
            $this->waitFor(static fn (): bool => $server->getConnectionCount() === 0);
            $this->assertSame('', $client->readUntilEof());
        });

        $this->assertFalse($called);
    }

    #[Test]
    public function partialHeadersCloseAfterHeaderTimeout(): void
    {
        $server = $this->startHttpServer(new HttpServerOptions(
            requestHeaderTimeout: 0.05,
            requestBodyTimeout: 0.05,
        ));
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'unexpected'));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $client->write("GET / HTTP/1.1\r\nHost: example.test\r\nX-Incomplete: yes");
            delay(0.15);
            $this->waitFor(static fn (): bool => $server->getConnectionCount() === 0);
            $this->assertSame('', $client->readUntilEof());
        });
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function partialBodyProvider(): iterable
    {
        yield 'content length body' => ["Content-Length: 10\r\n\r\nabc"];
        yield 'chunked chunk size' => ["Transfer-Encoding: chunked\r\n\r\n5\r\nab"];
        yield 'chunked trailers' => ["Transfer-Encoding: chunked\r\n\r\n0\r\nX-Trailer: value\r\n"];
    }

    #[Test]
    #[DataProvider('partialBodyProvider')]
    public function partialBodyClosesAfterBodyDeadline(string $tail): void
    {
        $server = $this->startHttpServer(new HttpServerOptions(
            requestHeaderTimeout: 0.05,
            requestBodyTimeout: 0.1,
        ));
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            try {
                (string) $request->getBody();
            } catch (\Throwable) {
            }

            return new Response(200, [], 'body-error');
        });

        $this->inCoroutine(function () use ($server, $tail): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("POST /upload HTTP/1.1\r\nHost: $host\r\n" . $tail);
            delay(0.2);
            $this->waitFor(static fn (): bool => $server->getConnectionCount() === 0);
            $client->readUntilEof();
        });
    }

    #[Test]
    public function unfinishedBodyAfterResponseClosesConnectionInsteadOfDraining(): void
    {
        $server = $this->startHttpServer(new HttpServerOptions(
            requestHeaderTimeout: 1.0,
            requestBodyTimeout: 2.0,
        ));
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'early'));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("POST /early HTTP/1.1\r\nHost: $host\r\nContent-Length: 10\r\n\r\nabc");
            $response = $client->readResponse();
            $this->assertSame(200, $response->status);
            $this->assertSame('early', $response->body);

            $started = \hrtime(true);
            $this->assertSame('', $client->readUntilEof());
            $this->assertLessThan(0.5, (\hrtime(true) - $started) / 1_000_000_000);
            $this->waitFor(static fn (): bool => $server->getConnectionCount() === 0);
        });
    }

    #[Test]
    public function explicitZeroTimeoutsDisableServerDefaultTimeouts(): void
    {
        $server = $this->startHttpServer(
            new HttpServerOptions(
                keepAliveTimeout: 0.0,
                requestHeaderTimeout: 0.0,
                requestBodyTimeout: 0.0,
            ),
            '127.0.0.1:0',
            new ServerOptions(readTimeout: 0.05, idleTimeout: 0.05),
        );
        $server->setHandler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            ['Content-Type' => 'text/plain'],
            $request->getUri()->getPath(),
        ));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /slow HTTP/1.1\r\nHost: $host");
            delay(0.12);
            $client->write("\r\n\r\n");
            $first = $client->readResponse();
            $this->assertSame(200, $first->status);
            $this->assertSame('/slow', $first->body);

            delay(0.12);
            $client->write("GET /second HTTP/1.1\r\nHost: $host\r\nConnection: close\r\n\r\n");
            $second = $client->readResponse();
            $this->assertSame(200, $second->status);
            $this->assertSame('/second', $second->body);
            $this->assertSame('', $client->readUntilEof());
        });
    }

    #[Test]
    public function keepAliveIdleConnectionClosesAfterTimeout(): void
    {
        $server = $this->startHttpServer(new HttpServerOptions(keepAliveTimeout: 0.05));
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /first HTTP/1.1\r\nHost: $host\r\n\r\n");
            $response = $client->readResponse();
            $this->assertSame(200, $response->status);

            delay(0.15);
            $this->waitFor(static fn (): bool => $server->getConnectionCount() === 0);
            $this->assertSame('', $client->readUntilEof());
        });
    }

    #[Test]
    public function leadingEmptyLinesBeforeRequestLineAreLimited(): void
    {
        $server = $this->startHttpServer(new HttpServerOptions(maxLeadingEmptyLines: 2));
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("\r\n\r\n\r\nGET / HTTP/1.1\r\nHost: $host\r\n\r\n");
            $response = $client->readResponse();
            $this->assertSame(400, $response->status);
            $this->assertSame('close', \strtolower((string) $response->getHeader('Connection')));
            $this->waitFor(static fn (): bool => $server->getConnectionCount() === 0);
            $this->assertSame('', $client->readUntilEof());
        });
    }
}
