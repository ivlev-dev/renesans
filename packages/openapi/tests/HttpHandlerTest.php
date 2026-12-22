<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\ServerRequest;
use Renesans\OpenApi\Document;
use Renesans\OpenApi\OpenApiBuilder;
use Renesans\OpenApi\OpenApiGenerator;
use Renesans\OpenApi\OpenApiHandler;
use Renesans\OpenApi\SwaggerUiHandler;

final class HttpHandlerTest extends TestCase
{
    private function document(): Document
    {
        $builder = new OpenApiBuilder('API', '1.0.0', 'Описание');
        $builder->path('/ping', 'GET', [
            'operationId' => 'ping',
            'responses' => ['200' => ['description' => 'OK']],
        ]);

        return $builder->build();
    }

    public function testOpenApiHandlerReturnsJson(): void
    {
        $document = $this->document();
        $handler = new OpenApiHandler($document);
        $response = $handler->handle(new ServerRequest('GET', '/openapi.json'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame($document->toJson(), (string) $response->getBody());

        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('1.0.0', $decoded['info']['version']);
        self::assertSame('/ping', $decoded['paths'] ? array_key_first($decoded['paths']) : null);
    }

    public function testOpenApiHandlerHeadAndMethodNotAllowed(): void
    {
        $handler = new OpenApiHandler($this->document());

        $head = $handler->handle(new ServerRequest('HEAD', '/openapi.json'));
        self::assertSame(200, $head->getStatusCode());
        self::assertSame('', (string) $head->getBody());
        self::assertSame('application/json; charset=utf-8', $head->getHeaderLine('Content-Type'));

        $post = $handler->handle(new ServerRequest('POST', '/openapi.json'));
        self::assertSame(405, $post->getStatusCode());
        self::assertSame('GET, HEAD', $post->getHeaderLine('Allow'));
        self::assertSame('application/json; charset=utf-8', $post->getHeaderLine('Content-Type'));
    }

    public function testOpenApiHandlerAcceptsBuilderAndGenerator(): void
    {
        $builder = new OpenApiBuilder('API', '1.0.0');
        $builderResponse = (new OpenApiHandler($builder))->handle(new ServerRequest('GET', '/openapi.json'));
        self::assertSame(200, $builderResponse->getStatusCode());
        $builderData = json_decode((string) $builderResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('3.1.0', $builderData['openapi']);

        $generator = new OpenApiGenerator();
        $generator->route('GET', '/ping', null, [
            'operationId' => 'ping',
            'responses' => ['200' => ['description' => 'OK']],
        ]);
        $generatorResponse = (new OpenApiHandler($generator))->handle(new ServerRequest('GET', '/openapi.json'));
        self::assertSame(200, $generatorResponse->getStatusCode());
        $decoded = json_decode((string) $generatorResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('/ping', $decoded['paths']);
    }

    public function testSwaggerUiHandlerRendersHtmlAndEscapesInput(): void
    {
        $handler = new SwaggerUiHandler(
            specUrl: '/openapi.json?x=<tag>"quote"',
            title: '<script>alert(1)</script>',
        );
        $response = $handler->handle(new ServerRequest('GET', '/'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));

        $html = (string) $response->getBody();
        self::assertStringContainsString('<!DOCTYPE html>', $html);
        self::assertStringContainsString('swagger-ui', $html);
        self::assertStringContainsString('swagger-ui-dist@5.36.0/swagger-ui.css', $html);
        self::assertStringContainsString('swagger-ui-dist@5.36.0/swagger-ui-bundle.js', $html);
        self::assertStringContainsString('integrity="sha384-z/AtSaOHGn5MJ5auAHXUypohywlIWLBZo1jeGmhdpVIbCnFhxAH92cwdV41oyINc"', $html);
        self::assertStringContainsString('integrity="sha384-fUpRgC19yPykTqzdrUbdAg8NTiu16NEKf9U12J+IJWCg8/1mEI8f2+PEIz60Wyd+"', $html);
        self::assertStringContainsString('crossorigin="anonymous"', $html);
        self::assertStringNotContainsString('swagger-ui-dist@5/', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringNotContainsString('<tag>', $html);
        self::assertStringContainsString('\\u003Ctag\\u003E', $html);
        self::assertStringContainsString('\\u0022quote\\u0022', $html);
        self::assertSame($html, $handler->render());
    }

    public function testSwaggerUiHandlerHeadAndMethodNotAllowed(): void
    {
        $handler = new SwaggerUiHandler();

        $head = $handler->handle(new ServerRequest('HEAD', '/'));
        self::assertSame(200, $head->getStatusCode());
        self::assertSame('', (string) $head->getBody());

        $post = $handler->handle(new ServerRequest('POST', '/'));
        self::assertSame(405, $post->getStatusCode());
        self::assertSame('GET, HEAD', $post->getHeaderLine('Allow'));
        self::assertSame('text/html; charset=utf-8', $post->getHeaderLine('Content-Type'));
    }
}
