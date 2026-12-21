<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Auth\AuthenticationException;
use Renesans\Auth\AuthorizationException;
use Renesans\Http\Exception\HttpException;
use Renesans\Http\Exception\MethodNotAllowedException;
use Renesans\Http\Exception\NotFoundException;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Router;
use Renesans\Http\Tests\Support\Http2TestClient;
use Renesans\Serializer\RequestMapper;
use Renesans\Validation\Attribute\Email;
use Renesans\Validation\Attribute\NotBlank;
use Renesans\Validation\Validator;
use RuntimeException;

require_once __DIR__ . '/HttpTestCase.php';
require_once __DIR__ . '/Support/Http2Response.php';
require_once __DIR__ . '/Support/Http2TestClient.php';

final class HttpProblemDetailsTest extends HttpTestCase
{
    private function startErrorRouterServer(bool $debug = false): \Renesans\Http\HttpServer
    {
        $router = new Router();
        $router->setBodyMapper(new RequestMapper());
        $router->setValidator(new Validator());
        $router->get('/validation', static function (): ResponseInterface {
            throw new \Renesans\Validation\ValidationException(
                (new Validator())->validate(new ProblemDetailsDto()),
            );
        });
        $router->get('/authn', static function (): ResponseInterface {
            throw new AuthenticationException('Authentication required');
        });
        $router->get('/authz', static function (): ResponseInterface {
            throw new AuthorizationException(null, null, 'Forbidden action');
        });
        $router->get('/not-found', static function (): ResponseInterface {
            throw new NotFoundException('Item not found');
        });
        $router->get('/http-error', static function (): ResponseInterface {
            throw new HttpException(429, 'Slow down', ['Retry-After' => '30']);
        });
        $router->get('/method', static function (): ResponseInterface {
            throw new MethodNotAllowedException(['GET', 'POST']);
        });
        $router->get('/boom', static function (): ResponseInterface {
            throw new RuntimeException('very secret database failure');
        });
        $router->post('/dto', static fn (ProblemDetailsDto $dto): array => ['email' => $dto->email]);

        $server = $this->startHttpServer();
        $server->setProblemDetails(true);
        $server->setErrorDebug($debug);
        $server->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
            return $next->handle($request)->withHeader('X-Outer', 'yes');
        });
        $server->setHandler($router);

        return $server;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(TestResponse $response): array
    {
        $decoded = \json_decode($response->body, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    #[Test]
    public function validationAuthenticationAuthorizationNotFoundAndHttpExceptionsMapToProblemDetails(): void
    {
        $server = $this->startErrorRouterServer();

        $this->inCoroutine(function () use ($server): void {
            $validation = $this->httpRequest($server, 'GET', '/validation');
            $this->assertSame(422, $validation->status);
            $this->assertSame('application/problem+json', $validation->getHeader('Content-Type'));
            $this->assertSame('yes', $validation->getHeader('X-Outer'));
            $payload = $this->decode($validation);
            $this->assertSame('about:blank', $payload['type']);
            $this->assertSame(422, $payload['status']);
            $this->assertArrayHasKey('title', $payload);
            $this->assertArrayHasKey('detail', $payload);
            $this->assertArrayHasKey('email', $payload['errors']);
            $this->assertArrayHasKey('name', $payload['errors']);
            $this->assertArrayNotHasKey('trace', $payload);

            $authn = $this->httpRequest($server, 'GET', '/authn');
            $this->assertSame(401, $authn->status);
            $this->assertSame('application/problem+json', $authn->getHeader('Content-Type'));

            $authz = $this->httpRequest($server, 'GET', '/authz');
            $this->assertSame(403, $authz->status);
            $this->assertSame('application/problem+json', $authz->getHeader('Content-Type'));

            $notFound = $this->httpRequest($server, 'GET', '/not-found');
            $this->assertSame(404, $notFound->status);
            $this->assertSame('application/problem+json', $notFound->getHeader('Content-Type'));

            $httpError = $this->httpRequest($server, 'GET', '/http-error');
            $this->assertSame(429, $httpError->status);
            $this->assertSame('application/problem+json', $httpError->getHeader('Content-Type'));
            $this->assertSame('30', $httpError->getHeader('Retry-After'));
            $this->assertSame('Slow down', $this->decode($httpError)['detail']);

            $method = $this->httpRequest($server, 'GET', '/method');
            $this->assertSame(405, $method->status);
            $this->assertSame('GET, POST', $method->getHeader('Allow'));
            $this->assertSame('application/problem+json', $method->getHeader('Content-Type'));

            $body = \json_encode(['name' => 'ok', 'email' => 'bad'], \JSON_THROW_ON_ERROR);
            $invalidDto = $this->httpRequest(
                $server,
                'POST',
                '/dto',
                ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                $body,
            );
            $this->assertSame(422, $invalidDto->status);
            $this->assertSame('application/problem+json', $invalidDto->getHeader('Content-Type'));
            $this->assertArrayHasKey('email', $this->decode($invalidDto)['errors']);

            $validDto = $this->httpRequest(
                $server,
                'POST',
                '/dto',
                ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                \json_encode(['name' => 'ok', 'email' => 'ok@example.com'], \JSON_THROW_ON_ERROR),
            );
            $this->assertSame(200, $validDto->status);
            $this->assertSame('{"email":"ok@example.com"}', $validDto->body);
        });
    }

    #[Test]
    public function generic500ProblemDetailsDoesNotLeakSecretsAndDebugAddsTrace(): void
    {
        $server = $this->startErrorRouterServer();

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/boom');
            $this->assertSame(500, $response->status);
            $this->assertSame('application/problem+json', $response->getHeader('Content-Type'));
            $payload = $this->decode($response);
            $this->assertSame(500, $payload['status']);
            $this->assertSame('Internal Server Error', $payload['title']);
            $this->assertStringNotContainsString('secret', $response->body);
            $this->assertArrayNotHasKey('trace', $payload);
            $this->assertArrayNotHasKey('exception', $payload);
            $this->assertSame('yes', $response->getHeader('X-Outer'));
        });

        $debugServer = $this->startErrorRouterServer(true);

        $this->inCoroutine(function () use ($debugServer): void {
            $response = $this->httpRequest($debugServer, 'GET', '/boom');
            $this->assertSame(500, $response->status);
            $payload = $this->decode($response);
            $this->assertSame(RuntimeException::class, $payload['exception']);
            $this->assertIsArray($payload['trace']);
            $this->assertNotEmpty($payload['trace']);
            $this->assertStringContainsString('secret', $payload['detail']);
        });
    }

    #[Test]
    public function routerThrowsProblemDetailsForCustom404And405(): void
    {
        $router = new Router();
        $router->throwHttpExceptions();
        $router->get('/known', static fn (): array => ['ok' => true]);

        $server = $this->startHttpServer();
        $server->setProblemDetails(true);
        $server->setHandler($router);

        $this->inCoroutine(function () use ($server): void {
            $missing = $this->httpRequest($server, 'GET', '/missing');
            $this->assertSame(404, $missing->status);
            $this->assertSame('application/problem+json', $missing->getHeader('Content-Type'));
            $this->assertSame(404, $this->decode($missing)['status']);

            $wrongMethod = $this->httpRequest($server, 'POST', '/known');
            $this->assertSame(405, $wrongMethod->status);
            $this->assertSame('GET, HEAD', $wrongMethod->getHeader('Allow'));
            $this->assertSame('application/problem+json', $wrongMethod->getHeader('Content-Type'));
            $this->assertSame(405, $this->decode($wrongMethod)['status']);
        });
    }

    #[Test]
    public function customNotFoundAndMethodNotAllowedHandlersCanReturnJson(): void
    {
        $router = new Router();
        $router->setNotFoundHandler(static fn (): array => ['error' => 'not_found']);
        $router->setMethodNotAllowedHandler(
            static fn (): ResponseInterface => new Response(
                405,
                ['Content-Type' => 'application/json'],
                '{"error":"method_not_allowed"}',
            ),
        );
        $router->get('/known', static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $missing = $router->handle(new ServerRequest('GET', 'http://localhost/missing'));
        $this->assertSame(404, $missing->getStatusCode());

        $router2 = new Router();
        $router2->setMethodNotAllowedHandler(static fn (): ResponseInterface => new Response(
            405,
            ['Content-Type' => 'application/json'],
            '{"error":"method_not_allowed"}',
        ));
        $router2->get('/known', static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $wrongMethod = $router2->handle(new ServerRequest('POST', 'http://localhost/known'));
        $this->assertSame(405, $wrongMethod->getStatusCode());
        $this->assertSame('{"error":"method_not_allowed"}', (string) $wrongMethod->getBody());
        $this->assertSame('GET, HEAD', $wrongMethod->getHeaderLine('Allow'));
    }

    #[Test]
    public function customErrorHandlerStillWinsAndErrorResponsesWorkOverHttp2(): void
    {
        $router = new Router();
        $router->get('/auth', static function (): ResponseInterface {
            throw new AuthenticationException('nope');
        });

        $server = $this->startHttpServer();
        $server->setProblemDetails(true);
        $server->setHandler($router);

        $this->inCoroutine(function () use ($server): void {
            $transport = $this->connect($server->getAddress());
            $client = new Http2TestClient($transport, $server->getHost() . ':' . $server->getPort());
            $client->open();
            $streamId = $client->nextStreamId();
            $client->sendRequest($streamId, 'GET', '/auth');
            $response = $client->readResponse($streamId);
            $this->assertSame(401, $response->status);
            $this->assertSame('application/problem+json', $response->getHeader('content-type'));
        });

        $customServer = $this->startHttpServer();
        $customServer->setProblemDetails(true);
        $customServer->setHandler(static function (): ResponseInterface {
            throw new RuntimeException('boom');
        });
        $customServer->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
            return $next->handle($request)->withHeader('X-Outer', 'yes');
        });
        $customServer->setErrorHandler(static function (\Throwable $error): ResponseInterface {
            return new Response(503, ['Content-Type' => 'application/json'], '{"custom":"' . $error->getMessage() . '"}');
        });

        $this->inCoroutine(function () use ($customServer): void {
            $response = $this->httpRequest($customServer, 'GET', '/custom');
            $this->assertSame(503, $response->status);
            $this->assertSame('{"custom":"boom"}', $response->body);
            $this->assertSame('yes', $response->getHeader('X-Outer'));
        });
    }

    #[Test]
    public function customNotFoundHandlerReturnsAutoJsonThroughServer(): void
    {
        $router = new Router();
        $router->setNotFoundHandler(static fn (): array => ['error' => 'not_found']);
        $router->get('/known', static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $server = $this->startHttpServer();
        $server->setHandler($router);

        $this->inCoroutine(function () use ($server): void {
            $missing = $this->httpRequest($server, 'GET', '/missing');
            $this->assertSame(404, $missing->status);
            $this->assertSame('{"error":"not_found"}', $missing->body);
        });
    }
}

final class ProblemDetailsDto
{
    #[NotBlank]
    public string $name = '';

    #[Email]
    public string $email = '';
}
