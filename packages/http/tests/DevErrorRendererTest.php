<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Renesans\Application\Application;
use Renesans\Application\Exception\ApplicationException;
use Renesans\Application\HttpKernel;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Http\Dev\ErrorRenderer;
use Renesans\Http\Dev\HtmlErrorRenderer;
use Renesans\Http\Dev\JsonErrorRenderer;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Router;
use RuntimeException;

require_once __DIR__ . '/HttpTestCase.php';

final class DevErrorRendererTest extends HttpTestCase
{
    private function projectRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    private function throwSample(): never
    {
        throw new RuntimeException('Unsafe <script>alert("xss")</script> & "quotes"');
    }

    #[Test]
    public function devHtmlContainsTraceContextSnippetAndEscapesOutput(): void
    {
        $renderer = new HtmlErrorRenderer(projectRoot: $this->projectRoot());
        try {
            $this->throwSample();
        } catch (RuntimeException $error) {
            $request = new ServerRequest(
                'POST',
                'http://localhost/orders/42?token=topsecret-query&query=%3Cb%3Ebold%3C%2Fb%3E&page=2',
                [
                    'Accept' => 'text/html',
                    'Authorization' => 'Bearer very-secret-token',
                    'Cookie' => 'session=supersecret-cookie',
                    'X-Evil' => '<img src=x onerror=alert(1)>',
                    'X-Request-Id' => 'req-header-ignored',
                    'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
                ],
            );
            $request = $request
                ->withAttribute('_route', '/orders/{id}')
                ->withAttribute('_route_params', ['id' => '42'])
                ->withAttribute('request_id', 'req-123')
                ->withAttribute('_controller', 'OrderController::show');

            $response = $renderer->render($error, $request, true);
            $body = (string) $response->getBody();

            self::assertSame(500, $response->getStatusCode());
            self::assertSame('text/html; charset=UTF-8', $response->getHeaderLine('Content-Type'));
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));

            self::assertStringContainsString('RuntimeException', $body);
            self::assertStringContainsString('Unsafe &lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt; &amp; &quot;quotes&quot;', $body);
            self::assertStringNotContainsString('<script>alert', $body);
            self::assertStringContainsString('Stack trace', $body);
            self::assertStringContainsString('DevErrorRendererTest.php', $body);
            self::assertStringContainsString('file://', $body);
            self::assertStringContainsString('Code snippet', $body);
            self::assertStringContainsString('line highlight', $body);

            self::assertStringContainsString('POST', $body);
            self::assertStringContainsString('/orders/42', $body);
            self::assertStringContainsString('/orders/{id}', $body);
            self::assertStringContainsString('req-123', $body);
            self::assertStringContainsString('4bf92f3577b34da6a3ce929d0e0e4736', $body);
            self::assertStringContainsString('OrderController::show', $body);
            self::assertStringContainsString(PHP_VERSION, $body);
            self::assertStringContainsString('query[page]', $body);

            self::assertStringNotContainsString('topsecret-query', $body);
            self::assertStringNotContainsString('very-secret-token', $body);
            self::assertStringNotContainsString('supersecret-cookie', $body);
            self::assertStringContainsString('[REDACTED]', $body);
            self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $body);
            self::assertStringNotContainsString('<img src=x', $body);
        }
    }

    #[Test]
    public function productionHtmlDoesNotLeakDetails(): void
    {
        $renderer = new HtmlErrorRenderer(projectRoot: $this->projectRoot());

        try {
            $this->throwSample();
        } catch (RuntimeException $error) {
            $request = new ServerRequest('GET', 'http://localhost/secret-path?token=topsecret', [
                'Accept' => 'text/html',
                'Authorization' => 'Bearer very-secret-token',
            ]);
            $response = $renderer->render($error, $request, false);
            $body = (string) $response->getBody();

            self::assertSame(500, $response->getStatusCode());
            self::assertStringContainsString('500 Internal Server Error', $body);
            self::assertStringNotContainsString('Unsafe', $body);
            self::assertStringNotContainsString('RuntimeException', $body);
            self::assertStringNotContainsString('DevErrorRendererTest.php', $body);
            self::assertStringNotContainsString('Stack trace', $body);
            self::assertStringNotContainsString('secret-path', $body);
            self::assertStringNotContainsString('very-secret-token', $body);
        }
    }

    #[Test]
    public function rendererNegotiatesHtmlAndJsonByAcceptHeader(): void
    {
        $renderer = new ErrorRenderer(
            new HtmlErrorRenderer(projectRoot: $this->projectRoot()),
            new JsonErrorRenderer(),
        );

        try {
            $this->throwSample();
        } catch (RuntimeException $error) {
            $htmlRequest = (new ServerRequest('GET', 'http://localhost/boom', ['Accept' => 'text/html,application/xhtml+xml']))->withAttribute('request_id', 'r1');
            $html = $renderer->render($error, $htmlRequest, true);
            self::assertStringStartsWith('text/html', $html->getHeaderLine('Content-Type'));
            self::assertStringContainsString('Stack trace', (string) $html->getBody());

            $jsonRequest = new ServerRequest('GET', 'http://localhost/boom', ['Accept' => 'application/json']);
            $json = $renderer->render($error, $jsonRequest, true);
            self::assertSame('application/problem+json', $json->getHeaderLine('Content-Type'));
            $payload = json_decode((string) $json->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            self::assertSame(500, $payload['status']);
            self::assertSame(RuntimeException::class, $payload['exception']);
            self::assertNotEmpty($payload['trace']);

            $wildcard = $renderer->render($error, new ServerRequest('GET', 'http://localhost/boom', ['Accept' => '*/*']), false);
            self::assertSame('application/problem+json', $wildcard->getHeaderLine('Content-Type'));
            $prodPayload = json_decode((string) $wildcard->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($prodPayload);
            self::assertSame('Internal Server Error', $prodPayload['detail']);
            self::assertArrayNotHasKey('trace', $prodPayload);
            self::assertArrayNotHasKey('exception', $prodPayload);
            self::assertStringNotContainsString('Unsafe', (string) $wildcard->getBody());
        }
    }

    #[Test]
    public function httpServerUsesConfiguredRendererAndKeepsLegacyProblemDetails(): void
    {
        $router = new Router();
        $router->get('/boom', static function (): ResponseInterface {
            throw new RuntimeException('Server exploded <b>raw</b>');
        });

        $server = $this->startHttpServer();
        $server->setProblemDetails(true);
        $server->setErrorDebug(true);
        $server->setErrorRenderer(new ErrorRenderer(
            new HtmlErrorRenderer(projectRoot: $this->projectRoot()),
            new JsonErrorRenderer(),
        ));
        $server->setHandler($router);

        $this->inCoroutine(function () use ($server): void {
            $html = $this->httpRequest($server, 'GET', '/boom', ['Accept' => 'text/html']);
            self::assertSame(500, $html->status);
            $contentType = $html->getHeader('Content-Type');
            self::assertNotNull($contentType);
            self::assertStringStartsWith('text/html', $contentType);
            self::assertStringContainsString('RuntimeException', $html->body);
            self::assertStringContainsString('Server exploded &lt;b&gt;raw&lt;/b&gt;', $html->body);
            self::assertStringNotContainsString('<b>raw</b>', $html->body);
            self::assertStringContainsString('Stack trace', $html->body);

            $json = $this->httpRequest($server, 'GET', '/boom', ['Accept' => 'application/json']);
            self::assertSame(500, $json->status);
            self::assertSame('application/problem+json', $json->getHeader('Content-Type'));
            $payload = json_decode($json->body, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            self::assertSame(RuntimeException::class, $payload['exception']);
        });

        $prod = $this->startHttpServer();
        $prod->setErrorDebug(false);
        $prod->setErrorRenderer(new ErrorRenderer(
            new HtmlErrorRenderer(projectRoot: $this->projectRoot()),
            new JsonErrorRenderer(),
        ));
        $prod->setHandler($router);

        $this->inCoroutine(function () use ($prod): void {
            $html = $this->httpRequest($prod, 'GET', '/boom', ['Accept' => 'text/html']);
            self::assertSame(500, $html->status);
            self::assertStringNotContainsString('Server exploded', $html->body);
            self::assertStringNotContainsString('Stack trace', $html->body);

            $json = $this->httpRequest($prod, 'GET', '/boom', ['Accept' => 'application/json']);
            self::assertSame(500, $json->status);
            self::assertStringNotContainsString('Server exploded', $json->body);
            self::assertStringNotContainsString('trace', $json->body);
        });

        $legacy = $this->startHttpServer();
        $legacy->setProblemDetails(true);
        $legacy->setErrorDebug(true);
        $legacy->setHandler($router);

        $this->inCoroutine(function () use ($legacy): void {
            $response = $this->httpRequest($legacy, 'GET', '/boom');
            self::assertSame(500, $response->status);
            self::assertSame('application/problem+json', $response->getHeader('Content-Type'));
            self::assertStringContainsString('"trace"', $response->body);
        });
    }

    #[Test]
    public function httpKernelResolvesErrorRendererConfig(): void
    {
        $dir = sys_get_temp_dir() . '/renesans-kernel-renderer-' . bin2hex(random_bytes(8));
        mkdir($dir, 0777, true);

        try {
            $app = new Application($dir, new Config([
                'app' => ['debug' => true],
                'http' => [
                    'handler' => static fn (): ResponseInterface => new Response(200, ['Content-Type' => 'text/plain'], 'ok'),
                    'error_renderer' => true,
                ],
            ]), new Env());
            $kernel = new HttpKernel($app);
            $server = $kernel->getHttpServer();
            self::assertInstanceOf(ErrorRenderer::class, $server->getErrorRenderer());
            self::assertTrue($server->isErrorDebugEnabled());

            $invalidApp = new Application($dir, new Config([
                'http' => [
                    'handler' => static fn (): ResponseInterface => new Response(200),
                    'error_renderer' => 'missing.renderer',
                ],
            ]), new Env());
            $invalidKernel = new HttpKernel($invalidApp);
            $this->expectException(ApplicationException::class);
            $invalidKernel->getHttpServer();
        } finally {
            @rmdir($dir);
        }
    }
}
