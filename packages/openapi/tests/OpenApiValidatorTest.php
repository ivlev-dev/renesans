<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\OpenApi\Document;
use Renesans\OpenApi\OpenApiValidator;

final class OpenApiValidatorTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function validDocument(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'Test API',
                'version' => '1.0.0',
            ],
            'paths' => [
                '/items/{id}' => [
                    'get' => [
                        'operationId' => 'getItem',
                        'parameters' => [
                            [
                                'name' => 'id',
                                'in' => 'path',
                                'required' => true,
                                'schema' => ['type' => 'string'],
                            ],
                        ],
                        'responses' => [
                            '200' => [
                                'description' => 'OK',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/Item'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'Item' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string'],
                        ],
                        'required' => ['id'],
                    ],
                ],
            ],
        ];
    }

    public function testValidDocumentPasses(): void
    {
        $result = (new OpenApiValidator())->validate(new Document($this->validDocument()));

        self::assertTrue($result->isValid());
        self::assertSame([], $result->errors());
        self::assertSame([], $result->warnings());
        self::assertFalse($result->hasWarnings());
    }

    public function testMissingReferenceFails(): void
    {
        $data = $this->validDocument();
        $data['components']['schemas']['Item']['properties']['other'] = [
            '$ref' => '#/components/schemas/Missing',
        ];

        $result = (new OpenApiValidator())->validate($data);

        self::assertFalse($result->isValid());
        self::assertContains('Unresolved $ref: #/components/schemas/Missing', $result->errors());
    }

    public function testDuplicateOperationIdFails(): void
    {
        $data = $this->validDocument();
        $data['paths']['/items/{id}']['post'] = [
            'operationId' => 'getItem',
            'parameters' => [
                [
                    'name' => 'id',
                    'in' => 'path',
                    'required' => true,
                    'schema' => ['type' => 'string'],
                ],
            ],
            'responses' => [
                '200' => ['description' => 'OK'],
            ],
        ];

        $result = (new OpenApiValidator())->validate($data);

        self::assertFalse($result->isValid());
        self::assertContains('Duplicate operationId "getItem"', $result->errors());
    }

    public function testInvalidPathFails(): void
    {
        $data = $this->validDocument();
        $data['paths']['invalid'] = [
            'get' => [
                'operationId' => 'invalidPath',
                'responses' => ['200' => ['description' => 'OK']],
            ],
        ];

        $result = (new OpenApiValidator())->validate($data);

        self::assertFalse($result->isValid());
        self::assertContains('Path "invalid" must start with "/"', $result->errors());
    }

    public function testOpenApiVersionInfoAndPathsErrors(): void
    {
        $result = (new OpenApiValidator())->validate([
            'openapi' => '3.0.0',
            'info' => ['title' => '', 'version' => ''],
        ]);

        self::assertFalse($result->isValid());
        self::assertContains('Unsupported OpenAPI version "3.0.0"; expected "3.1.0"', $result->errors());
        self::assertContains('Missing or empty "info.title"', $result->errors());
        self::assertContains('Missing or empty "info.version"', $result->errors());
        self::assertContains('Missing "paths" object', $result->errors());
    }

    public function testSchemaValidationErrors(): void
    {
        $data = $this->validDocument();
        $data['components']['schemas']['Item'] = [
            'type' => 'unknown',
            'properties' => [
                'id' => ['type' => 'also-unknown'],
            ],
            'required' => ['missing'],
        ];

        $result = (new OpenApiValidator())->validate($data);

        self::assertFalse($result->isValid());
        self::assertContains('Schema "components.schemas.Item" has invalid type "unknown"', $result->errors());
        self::assertContains(
            'Schema "components.schemas.Item.properties.id" has invalid type "also-unknown"',
            $result->errors(),
        );
        self::assertContains(
            'Schema "components.schemas.Item" marks undefined property "missing" as required',
            $result->errors(),
        );
    }

    public function testPathParameterErrors(): void
    {
        $data = $this->validDocument();
        $data['paths']['/items/{id}']['get']['parameters'] = [
            [
                'name' => 'id',
                'in' => 'path',
                'required' => false,
                'schema' => ['type' => 'string'],
            ],
            [
                'name' => 'broken',
                'in' => 'body',
            ],
        ];

        $result = (new OpenApiValidator())->validate($data);

        self::assertFalse($result->isValid());
        self::assertContains('Path parameter "id" must be required', $result->errors());
        self::assertContains('Parameter "broken" of "GET /items/{id}" has invalid location', $result->errors());
    }

    public function testMissingPathTemplateParameterErrors(): void
    {
        $data = $this->validDocument();
        $data['paths']['/items/{id}']['get']['parameters'] = [];

        $result = (new OpenApiValidator())->validate($data);

        self::assertFalse($result->isValid());
        self::assertContains(
            'Path parameter "id" is not declared for "GET /items/{id}"',
            $result->errors(),
        );
    }

    public function testMissingOperationIdProducesWarning(): void
    {
        $data = $this->validDocument();
        unset($data['paths']['/items/{id}']['get']['operationId']);

        $result = (new OpenApiValidator())->validate($data);

        self::assertTrue($result->isValid());
        self::assertTrue($result->hasWarnings());
        self::assertContains('Operation "GET /items/{id}" has no operationId', $result->warnings());
    }

    public function testExternalRefProducesWarning(): void
    {
        $data = $this->validDocument();
        $data['components']['schemas']['Item']['properties']['external'] = [
            '$ref' => 'https://example.com/schema.json',
        ];

        $result = (new OpenApiValidator())->validate($data);

        self::assertTrue($result->isValid());
        self::assertContains('External $ref is not validated: https://example.com/schema.json', $result->warnings());
    }

    public function testMissingResponsesAndDescriptionErrors(): void
    {
        $data = $this->validDocument();
        unset($data['paths']['/items/{id}']['get']['responses']);

        $result = (new OpenApiValidator())->validate($data);
        self::assertContains('Operation "GET /items/{id}" is missing responses', $result->errors());

        $data = $this->validDocument();
        $data['paths']['/items/{id}']['get']['responses']['200'] = [];

        $result = (new OpenApiValidator())->validate($data);
        self::assertContains('Response "200" of "GET /items/{id}" is missing description', $result->errors());
    }

    public function testInvalidSecuritySchemeTypeError(): void
    {
        $data = $this->validDocument();
        $data['components']['securitySchemes'] = [
            'broken' => ['type' => 'magic'],
        ];

        $result = (new OpenApiValidator())->validate($data);

        self::assertFalse($result->isValid());
        self::assertContains('Security scheme "broken" has invalid type', $result->errors());
    }
}
