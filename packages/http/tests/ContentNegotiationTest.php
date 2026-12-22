<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use JsonSerializable;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Exception\NotAcceptableException;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Router;
use Renesans\Http\Serialization\CallbackFormatter;
use Renesans\Http\Serialization\ContentNegotiator;
use Renesans\Http\Tests\Support\Http2TestClient;
use Renesans\Serializer\Normalizer;
use Renesans\Serializer\XmlEncoder;

require_once __DIR__ . '/HttpTestCase.php';
require_once __DIR__ . '/Support/Http2Response.php';
require_once __DIR__ . '/Support/Http2TestClient.php';

final class ContentNegotiationTest extends HttpTestCase
{
    #[Test]
    public function routerAutoSerializesArraysDtosJsonSerializableScalarsAndNullToJson(): void
    {
        $router = new Router();
        $router->get('/array', static fn (): array => ['a' => 1, 'b' => [true, null]]);
        $router->get('/dto', static fn (): ContentNegotiationDto => new ContentNegotiationDto());
        $router->get('/json', static fn (): JsonSerializable => new class () implements JsonSerializable {
            /**
             * @return array<string, mixed>
             */
            public function jsonSerialize(): array
            {
                return ['custom' => true];
            }
        });
        $router->get('/scalar', static fn (): string => 'hello');
        $router->get('/null', static fn (): mixed => null);
        $router->get('/response', static fn (): ResponseInterface => new Response(
            201,
            ['Content-Type' => 'text/plain'],
            'raw',
        ));

        $cases = [
            ['/array', '{"a":1,"b":[true,null]}'],
            ['/dto', '{"name":"Alice","count":3}'],
            ['/json', '{"custom":true}'],
            ['/scalar', '"hello"'],
            ['/null', 'null'],
        ];

        foreach ($cases as [$path, $expectedBody]) {
            $response = $router->handle(new ServerRequest('GET', 'http://localhost' . $path));
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
            $this->assertSame($expectedBody, (string) $response->getBody());
        }

        $response = $router->handle(new ServerRequest('GET', 'http://localhost/response'));
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('text/plain', $response->getHeaderLine('Content-Type'));
        $this->assertSame('raw', (string) $response->getBody());
    }

    #[Test]
    public function acceptNegotiationSupportsJsonAndXmlWhenFormatterIsConfigured(): void
    {
        $normalizer = new Normalizer();
        $xml = new CallbackFormatter('application/xml', static function (mixed $value, callable $normalize): string {
            $normalized = $normalize($value, true);

            return (new XmlEncoder())->encode(
                \is_array($normalized) ? $normalized : ['value' => $normalized],
                'response',
            );
        });
        $negotiator = new ContentNegotiator(normalizer: $normalizer, xmlFormatter: $xml);

        $this->assertSame('application/json', $negotiator->negotiate(''));
        $this->assertSame('application/json', $negotiator->negotiate('application/json'));
        $this->assertSame('application/json', $negotiator->negotiate('application/vnd.api+json'));
        $this->assertSame('application/json', $negotiator->negotiate('application/xml;q=0.5, application/json;q=1'));
        $this->assertSame('application/xml', $negotiator->negotiate('application/xml'));
        $this->assertSame('application/xml', $negotiator->negotiate('text/xml, application/xml;q=0.9'));

        $xmlResponse = $negotiator->toResponse(
            new ContentNegotiationDto(),
            new ServerRequest('GET', 'http://localhost', ['Accept' => 'application/xml']),
        );
        $this->assertSame('application/xml', $xmlResponse->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('<?xml', (string) $xmlResponse->getBody());
        $this->assertStringContainsString('<name>Alice</name>', (string) $xmlResponse->getBody());

        $jsonResponse = $negotiator->toResponse(
            new ContentNegotiationDto(),
            new ServerRequest('GET', 'http://localhost', ['Accept' => 'application/json']),
        );
        $this->assertSame('application/json', $jsonResponse->getHeaderLine('Content-Type'));
        $this->assertSame('{"name":"Alice","count":3}', (string) $jsonResponse->getBody());

        $jsonOnly = new ContentNegotiator();
        try {
            $jsonOnly->negotiate('application/xml');
            $this->fail('Expected NotAcceptableException');
        } catch (NotAcceptableException $error) {
            $this->assertSame(406, $error->getStatusCode());
        }

        try {
            $jsonOnly->negotiate('text/html');
            $this->fail('Expected NotAcceptableException');
        } catch (NotAcceptableException $error) {
            $this->assertSame(406, $error->getStatusCode());
        }
    }

    #[Test]
    public function routerNegotiatesAcceptAndXmlFormatter(): void
    {
        $normalizer = new Normalizer();
        $router = new Router(contentNegotiator: new ContentNegotiator(
            normalizer: $normalizer,
            xmlFormatter: new CallbackFormatter('application/xml', static function (mixed $value, callable $normalize): string {
                $normalized = $normalize($value, true);

                return (new XmlEncoder())->encode(
                    \is_array($normalized) ? $normalized : ['value' => $normalized],
                    'response',
                );
            }),
        ));
        $router->get('/dto', static fn (): ContentNegotiationDto => new ContentNegotiationDto());

        $json = $router->handle(new ServerRequest('GET', 'http://localhost/dto', ['Accept' => 'application/json']));
        $this->assertSame('application/json', $json->getHeaderLine('Content-Type'));
        $this->assertSame('{"name":"Alice","count":3}', (string) $json->getBody());

        $xml = $router->handle(new ServerRequest('GET', 'http://localhost/dto', ['Accept' => 'application/xml']));
        $this->assertSame('application/xml', $xml->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('<name>Alice</name>', (string) $xml->getBody());

        $this->expectException(NotAcceptableException::class);
        $router->handle(new ServerRequest('GET', 'http://localhost/dto', ['Accept' => 'text/html']));
    }

    #[Test]
    public function autoJsonWorksOverHttp1AndHttp2(): void
    {
        $router = new Router();
        $router->get('/json', static fn (): array => ['ok' => true, 'path' => '/json']);

        $server = $this->startHttpServer();
        $server->setHandler($router);

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/json', ['Accept' => 'application/json']);
            $this->assertSame(200, $response->status);
            $this->assertSame('application/json', $response->getHeader('Content-Type'));
            $this->assertSame('{"ok":true,"path":"/json"}', $response->body);

            $transport = $this->connect($server->getAddress());
            $client = new Http2TestClient($transport, $server->getHost() . ':' . $server->getPort());
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendRequest($streamId, 'GET', '/json', ['accept' => 'application/json']);
            $http2 = $client->readResponse($streamId);
            $this->assertSame(200, $http2->status);
            $this->assertSame('application/json', $http2->getHeader('content-type'));
            $this->assertSame('{"ok":true,"path":"/json"}', $http2->body);
        });
    }
}

final class ContentNegotiationDto
{
    public string $name = 'Alice';

    public int $count = 3;
}
