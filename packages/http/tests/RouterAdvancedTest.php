<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Exception\UnsupportedMediaTypeException;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Router;
use Renesans\Http\Routing\Exception\ArgumentResolutionException;
use Renesans\Http\Routing\Exception\ControllerResolutionException;
use Renesans\Http\Routing\Exception\RouteNotFoundException;
use Renesans\Http\Routing\ServiceResolverInterface;
use Renesans\Serializer\RequestMapper;
use Renesans\Validation\Attribute\Email;
use Renesans\Validation\Attribute\NotBlank;
use Renesans\Validation\Attribute\Valid;
use Renesans\Validation\ValidationException;
use Renesans\Validation\Validator;

require_once __DIR__ . '/HttpTestCase.php';

final class RouterAdvancedTest extends HttpTestCase
{
    #[Test]
    public function groupsPrefixesNamesMiddlewareAndUrlGenerationWork(): void
    {
        $log = [];
        $middleware = static function (string $label) use (&$log): \Closure {
            return static function (ServerRequestInterface $request, RequestHandlerInterface $next) use (&$log, $label): ResponseInterface {
                $log[] = $label . ':before';
                $response = $next->handle($request);
                $log[] = $label . ':after';

                return $response->withAddedHeader('X-Mw', $label);
            };
        };

        $router = new Router();
        $router->group('/api', function (Router $router) use ($middleware, &$log): void {
            $router->group('/v1', function (Router $router) use ($middleware, &$log): void {
                $router->get('/users/{id:\d+}', static function (ServerRequestInterface $request, int $id) use (&$log): array {
                    $log[] = 'handler';
                    $log[] = $request->getAttribute('_route');

                    return ['id' => $id, 'route' => $request->getAttribute('_route')];
                }, [$middleware('route')])->name('users.show');

                $router->get('/items/{code:[A-Z]{2}\d{2}}', static fn (string $code): array => ['code' => $code])
                    ->name('items.show');
            }, ['middleware' => [$middleware('nested')], 'namePrefix' => 'v1.']);
        }, [$middleware('api')], 'api.');

        $response = $router->handle(new ServerRequest('GET', 'http://localhost/api/v1/users/42'));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $this->assertSame(['id' => 42, 'route' => '/api/v1/users/{id:\d+}'], \json_decode((string) $response->getBody(), true, 512, \JSON_THROW_ON_ERROR));
        $this->assertSame([
            'api:before',
            'nested:before',
            'route:before',
            'handler',
            '/api/v1/users/{id:\d+}',
            'route:after',
            'nested:after',
            'api:after',
        ], $log);
        $this->assertSame(['route', 'nested', 'api'], $response->getHeader('X-Mw'));

        $this->assertTrue($router->routeExists('api.v1.users.show'));
        $this->assertFalse($router->routeExists('missing'));
        $this->assertSame(
            '/api/v1/users/42?page=2&sort=desc',
            $router->route('api.v1.users.show', ['id' => 42, 'page' => 2], ['sort' => 'desc']),
        );
        $this->assertSame(
            '/api/v1/items/AB12?q=hello%20world',
            $router->route('api.v1.items.show', ['code' => 'AB12', 'q' => 'hello world']),
        );

        try {
            $router->route('api.v1.users.show', []);
            $this->fail('Expected InvalidArgumentException for missing route parameter');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('Missing required parameter "id"', $error->getMessage());
        }

        try {
            $router->route('missing.route');
            $this->fail('Expected RouteNotFoundException');
        } catch (RouteNotFoundException $error) {
            $this->assertSame(404, $error->getStatusCode());
        }

        try {
            $router->get('/duplicate', static fn (): ResponseInterface => new Response(200))->name('api.v1.users.show');
            $this->fail('Expected InvalidArgumentException for duplicate route name');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function perRouteMiddlewareRunsInsideGlobalMiddlewareInOrder(): void
    {
        $log = [];
        $make = static function (string $label) use (&$log): \Closure {
            return static function (ServerRequestInterface $request, RequestHandlerInterface $next) use (&$log, $label): ResponseInterface {
                $log[] = $label . ':before';
                $response = $next->handle($request);
                $log[] = $label . ':after';

                return $response;
            };
        };

        $router = new Router();
        $router->group('/api', function (Router $router) use ($make, &$log): void {
            $router->get('/order', static function () use (&$log): array {
                $log[] = 'handler';

                return ['ok' => true];
            })->middleware($make('route2'))->middleware($make('route1'));
        }, [$make('group')]);

        $server = $this->startHttpServer();
        $server->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next) use ($make): ResponseInterface {
            return $make('global')($request, $next);
        });
        $server->setHandler($router);

        $this->inCoroutine(function () use ($server): void {
            $response = $this->httpRequest($server, 'GET', '/api/order');
            $this->assertSame(200, $response->status);
            $this->assertSame('{"ok":true}', $response->body);
            $this->assertSame('application/json', $response->getHeader('Content-Type'));
        });

        $this->assertSame([
            'global:before',
            'group:before',
            'route2:before',
            'route1:before',
            'handler',
            'route1:after',
            'route2:after',
            'group:after',
            'global:after',
        ], $log);
    }

    #[Test]
    public function controllerArrayResolvesRouteParamsRequestAndServices(): void
    {
        $service = new RouterTestGreetingService();
        $resolver = new class ($service) implements ServiceResolverInterface {
            public function __construct(private readonly RouterTestGreetingService $service)
            {
            }

            public function has(string $id): bool
            {
                return $id === RouterTestGreetingService::class || $id === RouterTestGreetingServiceInterface::class;
            }

            public function get(string $id): mixed
            {
                if (!$this->has($id)) {
                    throw new \RuntimeException('Unknown service ' . $id);
                }

                return $this->service;
            }
        };

        $router = new Router();
        $router->setServiceResolver($resolver);
        $router->get('/users/{id}/{slug}', [RouterTestController::class, 'show']);
        $router->get('/static/{id}', [RouterTestController::class, 'staticAction']);

        $response = $router->handle(new ServerRequest('GET', 'http://localhost/users/7/hello'));
        $this->assertSame(200, $response->getStatusCode());
        $payload = \json_decode((string) $response->getBody(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame([
            'id' => 7,
            'slug' => 'hello',
            'greeting' => 'hello, 7',
            'path' => '/users/7/hello',
        ], $payload);

        $staticResponse = $router->handle(new ServerRequest('GET', 'http://localhost/static/12'));
        $this->assertSame('{"id":12}', (string) $staticResponse->getBody());

        $missing = new Router();
        $missing->get('/broken', ['Renesans\\Http\\Tests\\DoesNotExistController', 'index']);

        $this->expectException(ControllerResolutionException::class);
        $missing->handle(new ServerRequest('GET', 'http://localhost/broken'));
    }

    #[Test]
    public function dtoBodyMappingValidationAndResolutionErrorsWork(): void
    {
        $router = new Router();
        $router->setBodyMapper(new RequestMapper());
        $router->setValidator(new Validator());
        $router->post('/users', [RouterTestController::class, 'create']);
        $router->get('/numbers/{id}', static fn (int $id): array => ['id' => $id]);
        $router->get('/query', static fn (?string $filter = null, int $limit = 10): array => [
            'filter' => $filter,
            'limit' => $limit,
        ]);

        $validBody = \json_encode([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'address' => ['city' => 'Paris'],
        ], \JSON_THROW_ON_ERROR);
        $validRequest = new ServerRequest(
            'POST',
            'http://localhost/users',
            ['Content-Type' => 'application/json'],
            $validBody,
        );
        $response = $router->handle($validRequest);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            '{"name":"Alice","email":"alice@example.com","city":"Paris"}',
            (string) $response->getBody(),
        );

        $invalidBody = \json_encode([
            'name' => '',
            'email' => 'not-an-email',
            'address' => ['city' => ''],
        ], \JSON_THROW_ON_ERROR);
        $invalidRequest = new ServerRequest(
            'POST',
            'http://localhost/users',
            ['Content-Type' => 'application/json'],
            $invalidBody,
        );

        try {
            $router->handle($invalidRequest);
            $this->fail('Expected ValidationException');
        } catch (ValidationException $exception) {
            $errors = $exception->getErrors();
            $this->assertArrayHasKey('name', $errors);
            $this->assertArrayHasKey('email', $errors);
            $this->assertArrayHasKey('address.city', $errors);
        }

        $malformed = new ServerRequest(
            'POST',
            'http://localhost/users',
            ['Content-Type' => 'application/json'],
            '{"broken":',
        );

        try {
            $router->handle($malformed);
            $this->fail('Expected ArgumentResolutionException');
        } catch (ArgumentResolutionException $exception) {
            $this->assertSame(400, $exception->getStatusCode());
        }

        $wrongMediaType = new ServerRequest(
            'POST',
            'http://localhost/users',
            ['Content-Type' => 'text/plain'],
            'name=Alice',
        );

        try {
            $router->handle($wrongMediaType);
            $this->fail('Expected UnsupportedMediaTypeException');
        } catch (UnsupportedMediaTypeException $exception) {
            $this->assertSame(415, $exception->getStatusCode());
        }

        try {
            $router->handle(new ServerRequest('GET', 'http://localhost/numbers/abc'));
            $this->fail('Expected ArgumentResolutionException for invalid int');
        } catch (ArgumentResolutionException $exception) {
            $this->assertSame(400, $exception->getStatusCode());
        }

        $queryResponse = $router->handle(new ServerRequest('GET', 'http://localhost/query?filter=active&limit=25'));
        $this->assertSame('{"filter":"active","limit":25}', (string) $queryResponse->getBody());
    }

    #[Test]
    public function controllerResolutionAndArgumentPlansAreCachedPerRoute(): void
    {
        RouterCachingController::$constructed = 0;
        $router = new Router();
        $router->get('/cached/{id}', [RouterCachingController::class, 'show']);

        $first = $router->handle(new ServerRequest('GET', 'http://localhost/cached/1'));
        $second = $router->handle(new ServerRequest('GET', 'http://localhost/cached/2'));

        $this->assertSame('{"id":1}', (string) $first->getBody());
        $this->assertSame('{"id":2}', (string) $second->getBody());
        $this->assertSame(1, RouterCachingController::$constructed);
    }
}

interface RouterTestGreetingServiceInterface
{
    public function greet(string $name, int $id): string;
}

final class RouterTestGreetingService implements RouterTestGreetingServiceInterface
{
    public function greet(string $name, int $id): string
    {
        return $name . ', ' . $id;
    }
}

final class RouterTestController
{
    /**
     * @return array<string, mixed>
     */
    public function show(
        int $id,
        ServerRequestInterface $request,
        RouterTestGreetingServiceInterface $greeting,
        string $slug = 'default',
    ): array {
        return [
            'id' => $id,
            'slug' => $slug,
            'greeting' => $greeting->greet($slug, $id),
            'path' => $request->getUri()->getPath(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function staticAction(int $id): array
    {
        return ['id' => $id];
    }

    /**
     * @return array<string, mixed>
     */
    public function create(RouterTestCreateUserDto $dto): array
    {
        return [
            'name' => $dto->name,
            'email' => $dto->email,
            'city' => $dto->address?->city,
        ];
    }
}


final class RouterCachingController
{
    public static int $constructed = 0;

    public function __construct()
    {
        self::$constructed++;
    }

    /**
     * @return array<string, int>
     */
    public function show(int $id): array
    {
        return ['id' => $id];
    }
}

final class RouterTestCreateUserDto
{
    #[NotBlank]
    public string $name = '';

    #[Email]
    public string $email = '';

    #[Valid]
    public ?RouterTestAddressDto $address = null;
}

final class RouterTestAddressDto
{
    #[NotBlank]
    public string $city = '';
}
