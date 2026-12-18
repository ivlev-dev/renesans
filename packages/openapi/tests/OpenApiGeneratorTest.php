<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Router;
use Renesans\OpenApi\OpenApiGenerator;
use Renesans\OpenApi\OpenApiRoute;
use Renesans\OpenApi\OpenApiValidator;
use Renesans\OpenApi\RouteRegistry;
use Renesans\OpenApi\SchemaGenerator;
use Renesans\OpenApi\SecurityScheme;
use Renesans\OpenApi\Tests\Fixtures\CreateUserRequest;
use Renesans\OpenApi\Tests\Fixtures\HiddenController;
use Renesans\OpenApi\Tests\Fixtures\InvokableController;
use Renesans\OpenApi\Tests\Fixtures\TenantController;
use Renesans\OpenApi\Tests\Fixtures\UserController;
use Renesans\OpenApi\Tests\Fixtures\UserListResponse;
use Renesans\OpenApi\Tests\Fixtures\UserResponse;

require_once __DIR__ . '/Fixtures/Fixtures.php';

final class OpenApiGeneratorTest extends TestCase
{
    /**
     * @param array<string, mixed> $operation
     * @return array<string, mixed>
     */
    private function findParameter(array $operation, string $in, string $name): array
    {
        self::assertIsArray($operation['parameters'] ?? null);

        foreach ($operation['parameters'] as $parameter) {
            if (($parameter['in'] ?? null) === $in && ($parameter['name'] ?? null) === $name) {
                return $parameter;
            }
        }

        self::fail('Parameter ' . $in . ':' . $name . ' not found');
    }

    /**
     * @return array{router: Router, controller: UserController}
     */
    private function buildRouter(): array
    {
        $router = new Router();
        $controller = new UserController();

        $router->get('/users/{id}', [$controller, 'show']);
        $router->post('/users', [$controller, 'create']);
        $router->post('/users/form', [$controller, 'createForm']);
        $router->post('/users/param-body', [$controller, 'createParamBody']);
        $router->delete('/users/{id:\d+}', [$controller, 'delete']);
        $router->get('/users/search', [$controller, 'search']);
        $router->get('/users/generic', [$controller, 'generic']);
        $router->get('/users/responses', [$controller, 'withResponses']);
        $router->get('/users/parameter-attr/{id}', [$controller, 'parameterAttr']);
        $router->get('/ping', [$controller, 'publicPing']);
        $router->get('/old', [$controller, 'oldMethod']);
        $router->get('/hidden', [$controller, 'hiddenMethod']);
        $router->post('/invoke', new InvokableController());
        $router->get('/tenant', [new TenantController(), 'index']);
        $router->get('/hidden-controller', [new HiddenController(), 'index']);
        $router->get('/health', static fn (): array => []);
        $router->get('/noop', static function (): void {
        });

        return ['router' => $router, 'controller' => $controller];
    }

    public function testRouterExtractionWithControllersDtoAndAttributes(): void
    {
        $built = $this->buildRouter();
        $generator = OpenApiGenerator::fromRouter($built['router']);
        $generator
            ->info('Demo API', '1.0.0', 'Demo')
            ->securityScheme('apiKey', SecurityScheme::apiKey('X-Key'))
            ->securityScheme('bearerAuth', SecurityScheme::bearer());

        self::assertCount(17, $generator->routes());
        self::assertInstanceOf(SchemaGenerator::class, $generator->schemaGenerator());

        $document = $generator->generate();
        $data = $document->toArray();
        $paths = $data['paths'];

        self::assertArrayHasKey('/users/{id}', $paths);
        self::assertArrayNotHasKey('/users/{id:\d+}', $paths);
        self::assertArrayNotHasKey('/hidden', $paths);
        self::assertArrayNotHasKey('/hidden-controller', $paths);

        $show = $paths['/users/{id}']['get'];
        self::assertSame('getUser', $show['operationId']);
        self::assertSame('Get user', $show['summary']);
        self::assertSame('Returns a single user', $show['description']);
        self::assertSame(['users'], $show['tags']);
        self::assertSame([['bearerAuth' => ['read']]], $show['security']);

        $idParam = $this->findParameter($show, 'path', 'id');
        self::assertTrue($idParam['required']);
        self::assertSame('User id', $idParam['description']);
        self::assertSame(['type' => 'integer', 'example' => 42], $idParam['schema']);

        $includeParam = $this->findParameter($show, 'query', 'include');
        self::assertFalse($includeParam['required']);
        self::assertSame(
            ['type' => 'string', 'default' => 'basic', 'example' => 'profile'],
            $includeParam['schema'],
        );

        $traceParam = $this->findParameter($show, 'header', 'X-Trace');
        self::assertFalse($traceParam['required']);
        self::assertSame(['type' => 'string'], $traceParam['schema']);

        self::assertSame('User found', $show['responses']['200']['description']);
        self::assertSame(
            ['$ref' => '#/components/schemas/UserResponse'],
            $show['responses']['200']['content']['application/json']['schema'],
        );
        self::assertSame(
            ['schema' => ['type' => 'integer']],
            $show['responses']['200']['headers']['X-Rate-Limit'],
        );
        self::assertSame('Not found', $show['responses']['404']['description']);
        self::assertArrayNotHasKey('content', $show['responses']['404']);

        $create = $paths['/users']['post'];
        self::assertSame('createUser', $create['operationId']);
        self::assertSame(['users'], $create['tags']);
        self::assertSame([['apiKey' => []]], $create['security']);
        self::assertSame('New user payload', $create['requestBody']['description']);
        self::assertTrue($create['requestBody']['required']);
        self::assertSame(
            ['$ref' => '#/components/schemas/CreateUserRequest'],
            $create['requestBody']['content']['application/json']['schema'],
        );
        self::assertSame('Created', $create['responses']['201']['description']);
        self::assertSame(
            ['$ref' => '#/components/schemas/UserResponse'],
            $create['responses']['201']['content']['application/json']['schema'],
        );

        $form = $paths['/users/form']['post'];
        self::assertSame('Form payload', $form['requestBody']['description']);
        self::assertArrayHasKey('application/x-www-form-urlencoded', $form['requestBody']['content']);
        self::assertSame(
            ['$ref' => '#/components/schemas/CreateUserRequest'],
            $form['requestBody']['content']['application/x-www-form-urlencoded']['schema'],
        );

        $paramBody = $paths['/users/param-body']['post'];
        self::assertSame('Param body', $paramBody['requestBody']['description']);
        self::assertFalse($paramBody['requestBody']['required']);

        $delete = $paths['/users/{id}']['delete'];
        self::assertSame('deleteUser', $delete['operationId']);
        self::assertSame(['users'], $delete['tags']);
        self::assertSame([['apiKey' => []]], $delete['security']);
        self::assertSame(['type' => 'integer'], $this->findParameter($delete, 'path', 'id')['schema']);
        self::assertSame(['204' => ['description' => 'No Content']], $delete['responses']);

        $search = $paths['/users/search']['get'];
        $limit = $this->findParameter($search, 'query', 'limit');
        self::assertFalse($limit['required']);
        self::assertSame(['type' => 'integer', 'default' => 10], $limit['schema']);
        $q = $this->findParameter($search, 'query', 'q');
        self::assertFalse($q['required']);
        self::assertSame(['type' => 'string', 'nullable' => true], $q['schema']);
        self::assertSame(
            ['$ref' => '#/components/schemas/UserListResponse'],
            $search['responses']['200']['content']['application/json']['schema'],
        );

        $generic = $paths['/users/generic']['get'];
        self::assertSame(['200' => ['description' => 'OK']], $generic['responses']);

        $responses = $paths['/users/responses']['get'];
        self::assertSame('Container responses', $responses['summary']);
        self::assertSame('Ok', $responses['responses']['200']['description']);
        self::assertSame(
            ['$ref' => '#/components/schemas/UserResponse'],
            $responses['responses']['200']['content']['application/json']['schema'],
        );
        self::assertSame(['description' => 'Bad request'], $responses['responses']['400']);

        $parameterAttr = $paths['/users/parameter-attr/{id}']['get'];
        $paramId = $this->findParameter($parameterAttr, 'path', 'id');
        self::assertSame('From param', $paramId['description']);
        self::assertSame(['type' => 'integer'], $paramId['schema']);

        $ping = $paths['/ping']['get'];
        self::assertSame([], $ping['security']);
        self::assertSame(
            ['type' => 'array'],
            $ping['responses']['200']['content']['application/json']['schema'],
        );

        $old = $paths['/old']['get'];
        self::assertTrue($old['deprecated']);
        self::assertSame(['204' => ['description' => 'No Content']], $old['responses']);

        $invoke = $paths['/invoke']['post'];
        self::assertSame('invokeUser', $invoke['operationId']);
        self::assertSame(
            ['$ref' => '#/components/schemas/CreateUserRequest'],
            $invoke['requestBody']['content']['application/json']['schema'],
        );
        self::assertSame(
            ['$ref' => '#/components/schemas/UserResponse'],
            $invoke['responses']['201']['content']['application/json']['schema'],
        );

        $tenant = $paths['/tenant']['get'];
        $tenantParam = $this->findParameter($tenant, 'header', 'tenant');
        self::assertTrue($tenantParam['required']);
        self::assertSame('Tenant id', $tenantParam['description']);
        self::assertSame(['type' => 'string'], $tenantParam['schema']);

        $health = $paths['/health']['get'];
        self::assertSame('getHealth', $health['operationId']);
        self::assertSame(
            ['type' => 'array'],
            $health['responses']['200']['content']['application/json']['schema'],
        );

        $noop = $paths['/noop']['get'];
        self::assertSame(['204' => ['description' => 'No Content']], $noop['responses']);

        $components = $data['components'];
        self::assertSame('apiKey', $components['securitySchemes']['apiKey']['type']);
        self::assertSame('http', $components['securitySchemes']['bearerAuth']['type']);
        self::assertArrayHasKey('CreateUserRequest', $components['schemas']);
        self::assertArrayHasKey('UserResponse', $components['schemas']);
        self::assertArrayHasKey('UserListResponse', $components['schemas']);
        self::assertSame(
            ['$ref' => '#/components/schemas/UserResponse'],
            $components['schemas']['UserListResponse']['properties']['items']['items'],
        );
        self::assertSame(['name', 'email'], $components['schemas']['CreateUserRequest']['required']);
        self::assertSame('email', $components['schemas']['CreateUserRequest']['properties']['email']['format']);

        $validation = (new OpenApiValidator())->validate($document);
        self::assertTrue($validation->isValid());
        self::assertSame([], $validation->errors());
    }

    public function testRouterMetadataResolverAndRegistry(): void
    {
        $built = $this->buildRouter();
        $resolver = static function (OpenApiRoute $route): array {
            return $route->path === '/health' ? ['summary' => 'Health check', 'tags' => ['system']] : [];
        };

        $registry = RouteRegistry::fromRouter($built['router'], $resolver);
        self::assertCount(17, $registry->routes());
        self::assertSame('Health check', $registry->routes()[15]->metadata['summary']);

        $generator = OpenApiGenerator::fromRouter($built['router'], $resolver);
        $data = $generator->toArray();
        self::assertSame('Health check', $data['paths']['/health']['get']['summary']);
        self::assertSame(['system'], $data['paths']['/health']['get']['tags']);
    }

    public function testInvalidMetadataResolverReturnType(): void
    {
        $router = new Router();
        $router->get('/ping', static function (): void {
        });

        $this->expectException(InvalidArgumentException::class);
        RouteRegistry::fromRouter($router, static fn (OpenApiRoute $route): string => 'invalid');
    }

    public function testManualRoutesMetadataAndHiddenRoute(): void
    {
        $generator = new OpenApiGenerator();
        $generator
            ->route('GET', '/ping', null, [
                'operationId' => 'ping',
                'summary' => 'Ping',
                'responses' => ['200' => ['description' => 'Pong']],
            ])
            ->registerRoute('POST', '/hidden-manual', null, ['hidden' => true])
            ->addRoute(new OpenApiRoute('GET', '/extra', null, [
                'operationId' => 'extra',
                'tags' => ['misc'],
                'responses' => ['200' => ['description' => 'Extra']],
            ]))
            ->route('POST', '/created', null, [
                'operationId' => 'created',
                'responses' => ['201' => ['description' => 'Created']],
            ]);

        $data = $generator->toArray();

        self::assertArrayHasKey('/ping', $data['paths']);
        self::assertSame('Ping', $data['paths']['/ping']['get']['summary']);
        self::assertArrayNotHasKey('/hidden-manual', $data['paths']);
        self::assertSame('extra', $data['paths']['/extra']['get']['operationId']);
        self::assertSame(['misc'], $data['paths']['/extra']['get']['tags']);
        self::assertSame('created', $data['paths']['/created']['post']['operationId']);

        self::assertTrue((new OpenApiValidator())->validate($data)->isValid());
    }

    public function testAnyrRouteExpandsToConcreteMethods(): void
    {
        $generator = new OpenApiGenerator();
        $generator->route('ANY', '/anything', null, [
            'responses' => ['200' => ['description' => 'OK']],
        ]);

        $data = $generator->toArray();
        $methods = array_keys($data['paths']['/anything']);

        self::assertSame(['get', 'post', 'put', 'patch', 'delete'], $methods);
        self::assertCount(5, array_unique(array_map(
            static fn (array $operation): string => (string) $operation['operationId'],
            array_values($data['paths']['/anything']),
        )));
    }

    public function testRouterMultipleMethodsSamePath(): void
    {
        $router = new Router();
        $controller = new UserController();
        $router->get('/multi', [$controller, 'search']);
        $router->post('/multi', [$controller, 'create']);
        $router->put('/multi/{id:\d+}', [$controller, 'delete']);

        $data = OpenApiGenerator::fromRouter($router)->toArray();

        self::assertSame(['get', 'post'], array_keys($data['paths']['/multi']));
        self::assertSame(
            ['type' => 'integer'],
            $data['paths']['/multi/{id}']['put']['parameters'][0]['schema'],
        );
    }

    public function testMultipleMethodsSamePathAndParameters(): void
    {
        $generator = new OpenApiGenerator();
        $generator
            ->route('GET', '/items/{id}', null, [
                'operationId' => 'getItem',
                'responses' => ['200' => ['description' => 'OK']],
            ])
            ->route('PATCH', '/items/{id}', null, [
                'operationId' => 'patchItem',
                'responses' => ['200' => ['description' => 'OK']],
            ]);

        $data = $generator->toArray();

        self::assertSame(['get', 'patch'], array_keys($data['paths']['/items/{id}']));
        self::assertSame(
            ['type' => 'string'],
            $data['paths']['/items/{id}']['get']['parameters'][0]['schema'],
        );
        self::assertSame('id', $data['paths']['/items/{id}']['get']['parameters'][0]['name']);
    }
}
