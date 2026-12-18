<?php

declare(strict_types=1);

use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Router;
use Renesans\OpenApi\Document;
use Renesans\OpenApi\OpenApiGenerator;
use Renesans\OpenApi\OpenApiHandler;
use Renesans\OpenApi\OpenApiValidator;
use Renesans\OpenApi\SecurityScheme;
use Renesans\OpenApi\Tests\Fixtures\AddressDto;
use Renesans\OpenApi\Tests\Fixtures\ConstraintsDto;
use Renesans\OpenApi\Tests\Fixtures\CreateUserRequest;
use Renesans\OpenApi\Tests\Fixtures\GenericDto;
use Renesans\OpenApi\Tests\Fixtures\HiddenController;
use Renesans\OpenApi\Tests\Fixtures\InvokableController;
use Renesans\OpenApi\Tests\Fixtures\StatusEnum;
use Renesans\OpenApi\Tests\Fixtures\TenantController;
use Renesans\OpenApi\Tests\Fixtures\UserController;
use Renesans\OpenApi\Tests\Fixtures\UserResponse;
use Renesans\Reflection\ReflectionCache;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/packages/openapi/tests/Fixtures/Fixtures.php';

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$runBench = static function (string $name, string $notes, callable $operation) use ($budget, $warmup, $emit): void {
    try {
        for ($i = 0; $i < $warmup; $i++) {
            $operation();
        }

        $ops = 0;
        $elapsedNs = 0;
        $chunk = 32;

        while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $ops += $chunk;
            $chunk = min($chunk * 2, 8192);
        }

        $seconds = $elapsedNs / 1_000_000_000;
        $emit([
            'benchmark' => $name,
            'package' => 'openapi',
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
            'rtt_avg_ms' => null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ]);
    } catch (Throwable $error) {
        $emit([
            'benchmark' => $name,
            'package' => 'openapi',
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => $notes,
        ]);
    }
};

$reflection = new ReflectionCache();
$reflection->warmUp([AddressDto::class, ConstraintsDto::class, GenericDto::class, CreateUserRequest::class, UserResponse::class]);

$runBench('schema_simple_dto', 'SchemaGenerator simple DTO with warmed ReflectionCache', static function () use ($reflection): void {
    $generator = new \Renesans\OpenApi\SchemaGenerator($reflection);
    $generator->schemaForClass(AddressDto::class);
});

$runBench('schema_nested_dto', 'SchemaGenerator nested generic DTO with components', static function () use ($reflection): void {
    $generator = new \Renesans\OpenApi\SchemaGenerator($reflection);
    $generator->schemaForClass(GenericDto::class);
});

$runBench('schema_array_type', 'SchemaGenerator generic array doc type', static function () use ($reflection): void {
    $generator = new \Renesans\OpenApi\SchemaGenerator($reflection);
    $generator->schemaForTypeName('array<string, list<int>>');
});

$runBench('schema_enum', 'SchemaGenerator backed enum schema', static function () use ($reflection): void {
    $generator = new \Renesans\OpenApi\SchemaGenerator($reflection);
    $generator->schemaForTypeName(StatusEnum::class);
});

$runBench('schema_validation_dto', 'SchemaGenerator DTO with validation constraints', static function () use ($reflection): void {
    $generator = new \Renesans\OpenApi\SchemaGenerator($reflection);
    $generator->schemaForClass(ConstraintsDto::class);
});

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
$router->get('/v1/status', static fn (): StatusEnum => StatusEnum::Active);
$router->get('/v1/address', static fn (): AddressDto => new AddressDto('x'));
$router->get('/v1/users', static fn (): UserResponse => new UserResponse(1, 'x'));

$runBench('generator_from_router_20', 'OpenApiGenerator::fromRouter extracting 20 routes', static function () use ($router): void {
    OpenApiGenerator::fromRouter($router);
});

$generator = OpenApiGenerator::fromRouter($router);
$generator
    ->info('Benchmark API', '1.0.0', 'Benchmark')
    ->securityScheme('apiKey', SecurityScheme::apiKey('X-Key'))
    ->securityScheme('bearerAuth', SecurityScheme::bearer());

$document = $generator->generate();

$runBench('generator_generate', 'OpenApiGenerator::generate 20 routes and components', static function () use ($generator): void {
    $generator->generate();
});

$runBench('generator_to_array', 'OpenApiGenerator::toArray generate + array conversion', static function () use ($generator): void {
    $generator->toArray();
});

$runBench('document_to_json', 'Document::toJson pretty JSON encoding', static function () use ($document): void {
    $document->toJson();
});

$validationData = $generator->toArray();

$runBench('validator_validate_document', 'OpenApiValidator::validate generated document array', static function () use ($validationData): void {
    (new OpenApiValidator())->validate($validationData);
});

$runBench('validator_validate_object', 'OpenApiValidator::validate Document object', static function () use ($document): void {
    (new OpenApiValidator())->validate($document);
});

$handler = new OpenApiHandler($document);
$request = new ServerRequest('GET', '/openapi.json');

$runBench('handler_response_get', 'OpenApiHandler::handle GET cached Document', static function () use ($handler, $request): void {
    $handler->handle($request);
});
