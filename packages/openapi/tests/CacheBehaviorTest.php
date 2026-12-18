<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Http\Router;
use Renesans\OpenApi\Document;
use Renesans\OpenApi\OpenApiGenerator;
use Renesans\OpenApi\OpenApiValidator;
use Renesans\OpenApi\SchemaGenerator;
use Renesans\OpenApi\Tests\Fixtures\AddressDto;
use Renesans\OpenApi\Tests\Fixtures\GenericDto;
use Renesans\OpenApi\Tests\Fixtures\UserController;

require_once __DIR__ . '/Fixtures/Fixtures.php';

final class CacheBehaviorTest extends TestCase
{
    public function testSchemaGeneratorKeepsRepeatedSchemasAndDiagnosticsStable(): void
    {
        $generator = new SchemaGenerator();

        $first = $generator->schemaForClass(GenericDto::class);
        $second = $generator->schemaForClass(GenericDto::class);
        self::assertSame($first, $second);
        self::assertSame(['GenericDto', 'AddressDto'], array_keys($generator->components()));

        self::assertSame([], $generator->schemaForTypeName('MissingClass'));
        self::assertSame([], $generator->schemaForTypeName('MissingClass'));
        self::assertCount(2, $generator->diagnostics());

        self::assertSame(
            ['oneOf' => [[], ['type' => 'string']]],
            $generator->schemaForTypeName('MissingClass|string'),
        );
        self::assertCount(3, $generator->diagnostics());
    }

    public function testSchemaGeneratorSeparatesComponentCachesAcrossGenerators(): void
    {
        $first = new SchemaGenerator();
        $first->schemaForClass(AddressDto::class);

        $second = new SchemaGenerator();
        $second->schemaForClass(GenericDto::class);

        self::assertSame(
            ['$ref' => '#/components/schemas/AddressDto'],
            $first->schemaForClass(AddressDto::class),
        );
        self::assertArrayHasKey('AddressDto', $second->components());
        self::assertSame(
            ['$ref' => '#/components/schemas/AddressDto', 'nullable' => true],
            $second->components()['GenericDto']['properties']['single'],
        );
    }

    public function testDocumentCachesJsonPerFlags(): void
    {
        $document = new Document([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Тест', 'version' => '1.0.0'],
        ]);

        $pretty = $document->toJson();
        $compact = $document->toJson(JSON_UNESCAPED_UNICODE);

        self::assertStringContainsString("\n", $pretty);
        self::assertSame('Тест', json_decode($pretty, true, 512, JSON_THROW_ON_ERROR)['info']['title']);
        self::assertStringNotContainsString("\n", $compact);
        self::assertStringContainsString('"title":"Тест"', $compact);
        self::assertSame($pretty, $document->toJson());
    }

    public function testGeneratorRepeatedGenerationReflectsNewRoutes(): void
    {
        $generator = new OpenApiGenerator();
        $generator->route('GET', '/first', null, [
            'responses' => ['200' => ['description' => 'OK']],
        ]);

        $first = $generator->toArray();
        self::assertArrayHasKey('/first', $first['paths']);
        self::assertSame('getFirst', $first['paths']['/first']['get']['operationId']);
        self::assertSame($first, $generator->toArray());

        $generator->route('GET', '/second', null, [
            'responses' => ['200' => ['description' => 'OK']],
        ]);

        $second = $generator->toArray();
        self::assertArrayHasKey('/first', $second['paths']);
        self::assertArrayHasKey('/second', $second['paths']);
        self::assertSame('getSecond', $second['paths']['/second']['get']['operationId']);
    }

    public function testRouterBasedGenerationRepeatsDeterministically(): void
    {
        $router = new Router();
        $controller = new UserController();
        $router->get('/users/{id}', [$controller, 'show']);
        $router->post('/users', [$controller, 'create']);
        $router->get('/ping', [$controller, 'publicPing']);

        $generator = OpenApiGenerator::fromRouter($router);
        $first = $generator->toArray();
        $second = $generator->toArray();

        self::assertSame($first, $second);
        self::assertSame('getUser', $first['paths']['/users/{id}']['get']['operationId']);
    }

    public function testValidatorHandlesNumericStringRefsSafely(): void
    {
        $result = (new OpenApiValidator())->validate([
            'openapi' => '3.1.0',
            'info' => ['title' => 'API', 'version' => '1.0.0'],
            'paths' => [
                '/items' => [
                    'get' => [
                        'operationId' => 'getItems',
                        'responses' => [
                            '200' => [
                                'description' => 'OK',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '123'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        self::assertTrue($result->isValid());
        self::assertContains('External $ref is not validated: 123', $result->warnings());
    }
}
