<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Sse\SseEvent;
use Renesans\Http\Sse\SseResponse;
use Renesans\Http\Tests\Support\Http2TestClient;
use InvalidArgumentException;

use function Renesans\Coroutine\delay;

require_once __DIR__ . '/HttpTestCase.php';
require_once __DIR__ . '/Support/Http2Response.php';
require_once __DIR__ . '/Support/Http2TestClient.php';

final class SseTest extends HttpTestCase
{
    #[Test]
    public function formatsSingleAndMultilineEvents(): void
    {
        self::assertSame(
            "id: 7\nevent: message\ndata: hello, world\n\n",
            (new SseEvent('hello, world', id: '7', event: 'message'))->format(),
        );

        self::assertSame(
            "data: line 1\ndata: line 2\ndata: \n\n",
            SseEvent::message("line 1\nline 2\n")->format(),
        );

        self::assertSame(": ping\n\n", SseEvent::comment('ping')->format());
        self::assertSame(": line 1\n: line 2\n\n", SseEvent::comment("line 1\nline 2")->format());
        self::assertSame(
            "id: 5\nevent: ping\ndata: \n\n",
            SseEvent::message('', event: 'ping', id: '5')->format(),
        );
        self::assertSame(
            "event: update\nretry: 3000\ndata: {\"id\":1}\n\n",
            SseEvent::json(['id' => 1], 'update', retry: 3000)->format(),
        );
    }

    #[Test]
    public function rejectsControlCharactersInIdAndEventName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SseEvent('data', id: "bad\nid");
    }

    #[Test]
    public function rejectsNegativeRetryAndControlCharactersInComment(): void
    {
        try {
            new SseEvent('data', retry: -1);
            self::fail('Expected negative retry to be rejected');
        } catch (InvalidArgumentException) {
        }

        $this->expectException(InvalidArgumentException::class);
        new SseEvent('data', comment: "bad\0comment");
    }

    #[Test]
    public function parsesLastEventIdHeader(): void
    {
        self::assertNull(SseResponse::lastEventId(new ServerRequest('GET', 'http://localhost/events')));
        self::assertSame('evt-42', SseResponse::lastEventId(
            new ServerRequest('GET', 'http://localhost/events', ['Last-Event-ID' => ' evt-42 ']),
        ));
    }

    #[Test]
    public function streamsEventsOverHttp1Incrementally(): void
    {
        $server = $this->startHttpServer();
        $generated = [];
        $server->setHandler(static function () use (&$generated): ResponseInterface {
            return SseResponse::create(static function () use (&$generated): \Generator {
                $generated[] = 'first';
                yield new SseEvent('first payload', id: '1', event: 'message');
                delay(0.03);
                $generated[] = 'second';
                yield SseEvent::json(['n' => 2], 'message', '2');
                yield ': done' . "\n\n";
            }, ['X-Stream-Id' => 'sse-1']);
        });

        $this->inCoroutine(function () use ($server, &$generated): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write(
                "GET /events HTTP/1.1\r\nHost: $host\r\nAccept: text/event-stream\r\nAccept-Encoding: gzip\r\n\r\n",
            );

            $head = $client->readUntil("\r\n\r\n");
            self::assertStringContainsString('HTTP/1.1 200', $head);
            self::assertStringContainsString('Content-Type: text/event-stream', $head);
            self::assertStringContainsString('Cache-Control: no-cache', $head);
            self::assertStringContainsString('X-Accel-Buffering: no', $head);
            self::assertStringContainsString('X-Stream-Id: sse-1', $head);
            self::assertStringContainsString('Transfer-Encoding: chunked', $head);
            self::assertStringNotContainsString('Content-Encoding', $head);

            $first = $client->readUntil("data: first payload\n\n");
            self::assertSame(['first'], $generated);

            $second = $client->readUntil("data: {\"n\":2}\n\n");
            self::assertSame(['first', 'second'], $generated);
            self::assertStringContainsString('event: message', $first);
            self::assertStringContainsString('id: 2', $second);
        });
    }

    #[Test]
    public function acceptsCallableSourceAndOtherHttp2CompatibleHeaders(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static function (): ResponseInterface {
            return SseResponse::fromRequest(
                new ServerRequest('GET', 'http://localhost/events'),
                static fn (): array => [new SseEvent('ok')],
            );
        });

        $this->inCoroutine(function () use ($server): void {
            $client = $this->connect($server->getAddress());
            $host = $server->getHost() . ':' . $server->getPort();
            $client->write("GET /events HTTP/1.1\r\nHost: $host\r\n\r\n");
            $response = $client->readResponse();
            self::assertSame(200, $response->status);
            self::assertSame('text/event-stream', $response->getHeader('content-type'));
            self::assertSame('no-cache', $response->getHeader('cache-control'));
            self::assertStringContainsString('data: ok', $response->body);
        });
    }
    #[Test]
    public function mergesHeadersCaseInsensitivelyAndKeepsCallerValue(): void
    {
        $response = SseResponse::create([], [
            'content-type' => 'text/event-stream; charset=utf-8',
            'X-Custom' => 'value',
        ]);

        self::assertSame('text/event-stream; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame(['text/event-stream; charset=utf-8'], $response->getHeader('Content-Type'));
        self::assertSame('no-cache', $response->getHeaderLine('Cache-Control'));
        self::assertSame('no', $response->getHeaderLine('X-Accel-Buffering'));
        self::assertSame('value', $response->getHeaderLine('X-Custom'));
    }

    #[Test]
    public function streamsEventsOverHttp2WithoutCompression(): void
    {
        $server = $this->startHttpServer();
        $server->setHandler(static fn (): ResponseInterface => SseResponse::create([
            SseEvent::message('one', event: 'tick', id: '1'),
            SseEvent::message('two', event: 'tick', id: '2'),
        ]));

        $this->inCoroutine(function () use ($server): void {
            $transport = $this->connect($server->getAddress());
            $client = new Http2TestClient($transport, $server->getHost() . ':' . $server->getPort());
            $client->open();

            $streamId = $client->nextStreamId();
            $client->sendRequest($streamId, 'GET', '/events', ['accept-encoding' => 'gzip']);
            $response = $client->readResponse($streamId);

            self::assertSame(200, $response->status);
            self::assertSame('text/event-stream', $response->getHeader('content-type'));
            self::assertFalse($response->hasHeader('content-encoding'));
            self::assertStringContainsString("id: 1\nevent: tick\ndata: one\n\n", $response->body);
            self::assertStringContainsString("id: 2\nevent: tick\ndata: two\n\n", $response->body);
        });
    }

}
