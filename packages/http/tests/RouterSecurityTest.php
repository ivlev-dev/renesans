<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Error\ExceptionMapper;
use Renesans\Http\Exception\UnsupportedMediaTypeException;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Router;
use Renesans\Http\Routing\Exception\ArgumentResolutionException;
use Renesans\Serializer\Exception\UnsupportedMediaTypeException as SerializerUnsupportedMediaTypeException;
use RuntimeException;

final class RouterSecurityTest extends TestCase
{
    private static function request(string $method, string $path): ServerRequest
    {
        return new ServerRequest($method, 'http://localhost' . $path);
    }

    private static function text(string $body): \Closure
    {
        return static fn (): ResponseInterface => new Response(200, [], $body);
    }

    #[Test]
    public function unknownMethodsShareBoundedWildcardIndexWithoutGrowingCache(): void
    {
        $router = new Router();
        $router->get('/ping', self::text('pong'));
        $router->any('/any/{id}', static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            [],
            'any:' . $request->getAttribute('id'),
        ));
        $router->addRoute('PROPFIND', '/dav/{id}', static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            [],
            'propfind:' . $request->getAttribute('id'),
        ));

        for ($index = 0; $index < 500; $index++) {
            $response = $router->handle(self::request('METHOD' . $index, '/missing'));
            self::assertSame(404, $response->getStatusCode());
        }

        self::assertSame('any:7', (string) $router->handle(self::request('UNKNOWNEXTENSION', '/any/7'))->getBody());
        self::assertSame('propfind:9', (string) $router->handle(self::request('PROPFIND', '/dav/9'))->getBody());
        self::assertSame('pong', (string) $router->handle(self::request('GET', '/ping'))->getBody());

        $property = new \ReflectionProperty(Router::class, 'methodIndexes');
        /** @var array<string, mixed> $indexes */
        $indexes = $property->getValue($router);
        self::assertCount(3, $indexes);
    }

    #[Test]
    public function dotSegmentsAndEncodedSlashesAreNormalizedBeforeMatching(): void
    {
        $router = new Router();
        $router->get('/admin/{id}', static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            [],
            'admin:' . $request->getAttribute('id'),
        ));
        $router->get('/files/{name}', static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            [],
            'file:' . $request->getAttribute('name'),
        ));
        $router->get('/projects/{path:.+}', static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            [],
            'project:' . $request->getAttribute('path'),
        ));
        $router->get('/a/c', self::text('ac'));
        $router->get('/a/', self::text('a-slash'));

        self::assertSame('admin:7', (string) $router->handle(self::request('GET', '/files/..%2F..%2Fadmin%2F7'))->getBody());
        self::assertSame('admin:8', (string) $router->handle(self::request('GET', '/admin/..%2Fadmin%2F8'))->getBody());
        self::assertSame(404, $router->handle(self::request('GET', '/files/..%2Fsecret'))->getStatusCode());
        self::assertSame(404, $router->handle(self::request('GET', '/projects/%2e%2e/%2e%2e/secret'))->getStatusCode());
        self::assertSame(404, $router->handle(self::request('GET', '/files/a%2Fb'))->getStatusCode());
        self::assertSame('ac', (string) $router->handle(self::request('GET', '/a/b/../c'))->getBody());
        self::assertSame('a-slash', (string) $router->handle(self::request('GET', '/a/b/..'))->getBody());
        self::assertSame('project:a/b', (string) $router->handle(self::request('GET', '/projects/a%2Fb'))->getBody());
        self::assertSame('project:a%2Fb', (string) $router->handle(self::request('GET', '/projects/a%252Fb'))->getBody());
        self::assertSame('project:%2e%2e', (string) $router->handle(self::request('GET', '/projects/%252e%252e'))->getBody());
        self::assertSame('project:hello world', (string) $router->handle(self::request('GET', '/projects/hello%20world'))->getBody());
    }

    #[Test]
    public function internalBodyMapperFailureMessageIsNotExposedToClient(): void
    {
        $secret = 'internal-database-credentials-details';
        $previous = new RuntimeException($secret);
        $router = new Router();
        $router->setBodyMapper(static function (ServerRequestInterface $request, string $class) use ($previous): never {
            throw $previous;
        });
        $router->post('/dto', static fn (RouterSecurityDto $dto): array => ['name' => $dto->name]);

        try {
            $router->handle(self::request('POST', '/dto'));
            self::fail('Expected ArgumentResolutionException');
        } catch (ArgumentResolutionException $error) {
            self::assertStringNotContainsString($secret, $error->getMessage());
            self::assertSame($previous, $error->getPrevious());

            $response = (new ExceptionMapper())->toResponse($error);
            self::assertStringNotContainsString($secret, (string) $response->getBody());
        }
    }

    #[Test]
    public function internalUnsupportedMediaTypeMessageIsNotExposedToClient(): void
    {
        $secret = 'internal-content-type-secret-details';
        $previous = new SerializerUnsupportedMediaTypeException('application/x-secret', $secret);
        $router = new Router();
        $router->setBodyMapper(static function (ServerRequestInterface $request, string $class) use ($previous): never {
            throw $previous;
        });
        $router->post('/dto', static fn (RouterSecurityDto $dto): array => ['name' => $dto->name]);

        try {
            $router->handle(self::request('POST', '/dto'));
            self::fail('Expected UnsupportedMediaTypeException');
        } catch (UnsupportedMediaTypeException $error) {
            self::assertStringNotContainsString($secret, $error->getMessage());
            self::assertSame($previous, $error->getPrevious());

            $response = (new ExceptionMapper())->toResponse($error);
            self::assertStringNotContainsString($secret, (string) $response->getBody());
        }
    }

    #[Test]
    public function foreignExceptionsDoNotLeakMessagesIntoProblemDetails(): void
    {
        $mapper = new ExceptionMapper();
        $secret = 'select password from users where id=1';
        $named = new NotFoundException($secret);
        $namedResponse = $mapper->toResponse($named);
        self::assertSame(500, $namedResponse->getStatusCode());
        self::assertStringNotContainsString($secret, (string) $namedResponse->getBody());
        self::assertStringNotContainsString('NotFoundException', (string) $namedResponse->getBody());

        $statusError = new class ($secret) extends \RuntimeException {
            public function __construct(string $message)
            {
                parent::__construct($message);
            }

            public function getStatusCode(): int
            {
                return 404;
            }

            /**
             * @return array<string, string>
             */
            public function getHeaders(): array
            {
                return ['X-Secret' => 'should-not-leak'];
            }
        };

        $statusResponse = $mapper->toResponse($statusError);
        self::assertSame(404, $statusResponse->getStatusCode());
        self::assertStringNotContainsString($secret, (string) $statusResponse->getBody());
        self::assertStringContainsString('Not Found', (string) $statusResponse->getBody());
        self::assertFalse($statusResponse->hasHeader('X-Secret'));
        self::assertStringContainsString($secret, (string) $mapper->toResponse($statusError, true)->getBody());
    }
}

final class RouterSecurityDto
{
    public string $name = '';
}

final class NotFoundException extends \RuntimeException
{
}
