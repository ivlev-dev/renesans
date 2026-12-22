<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Renesans\OpenApi\Attribute\ApiParam;
use Renesans\OpenApi\Attribute\ApiSecurity;
use Renesans\OpenApi\Attribute\ApiTag;
use Renesans\OpenApi\Internal\OperationGenerator;
use Renesans\OpenApi\OpenApiGenerator;
use Renesans\OpenApi\SchemaGenerator;
use Renesans\OpenApi\Tests\Fixtures\UserController;

require_once __DIR__ . '/Fixtures/Fixtures.php';

final class GeneratorProbeDto
{
    public string $name = '';
}

#[ApiTag('class-tag')]
#[ApiSecurity('classAuth', ['read'])]
final class GeneratorFallbackController
{
    /** @return array<string, mixed> */
    #[ApiTag('method-tag')]
    public function methodTagged(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function classTagged(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    #[ApiTag('method-tag2')]
    #[ApiSecurity('methodAuth', ['write'])]
    public function methodSecurity(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function implicitDto(GeneratorProbeDto $payload, int $limit = 5): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function attributeParams(
        #[ApiParam(name: 'id', in: 'path', type: 'integer', description: 'Id', deprecated: true)]
        int $id,
        string $optional = 'x',
        ?string $nullable = null,
    ): array {
        return [];
    }

    /** @return array<string, mixed> */
    public function invalidParam(
        #[ApiParam(name: 'x', in: 'invalid', type: 'string')]
        string $x,
    ): array {
        return [];
    }
}

final class OperationGeneratorTest extends TestCase
{
    public function testNormalizePathHandlesPatternsNestingDuplicatesAndInvalidSegments(): void
    {
        $generator = new OperationGenerator(new SchemaGenerator());

        $info = $generator->normalizePath('/users/{id:\\d+}/posts/{slug:[a-z]+}/{id}');
        self::assertSame('/users/{id}/posts/{slug}/{id}', $info['path']);
        self::assertSame(['id', 'slug'], $info['params']);
        self::assertSame(['id' => '\\d+', 'slug' => '[a-z]+'], $info['patterns']);

        $nested = $generator->normalizePath('/x/{id:[0-9]{1,3}}');
        self::assertSame('/x/{id}', $nested['path']);
        self::assertSame(['id'], $nested['params']);
        self::assertSame(['id' => '[0-9]{1,3}'], $nested['patterns']);

        $defaultPattern = $generator->normalizePath('/x/{id:[^/]+}');
        self::assertSame('/x/{id}', $defaultPattern['path']);
        self::assertSame([], $defaultPattern['patterns']);

        $invalidName = $generator->normalizePath('/x/{bad-name}/{ok}');
        self::assertSame('/x/{bad-name}/{ok}', $invalidName['path']);
        self::assertSame(['ok'], $invalidName['params']);

        $unclosed = $generator->normalizePath('/x/{unclosed');
        self::assertSame('/x/{unclosed', $unclosed['path']);
        self::assertSame([], $unclosed['params']);

        self::assertSame($info, $generator->normalizePath('/users/{id:\\d+}/posts/{slug:[a-z]+}/{id}'));
    }

    public function testMetadataOverridesAndMergesResponsesAndParameters(): void
    {
        $generator = new OpenApiGenerator();
        $generator->route('GET', '/users/{id}', [new UserController(), 'show'], [
            'operationId' => 'metaId',
            'summary' => 'Meta summary',
            'description' => 'Meta description',
            'tags' => ['meta', '', 123],
            'deprecated' => false,
            'security' => [['apiKey' => []]],
            'requestBody' => [
                'required' => false,
                'content' => ['application/json' => ['schema' => ['type' => 'object']]],
            ],
            'responses' => [
                '404' => ['description' => 'Meta missing'],
                '400' => 'ignored',
                '201' => ['description' => 'Created'],
            ],
            'parameters' => [
                ['name' => 'extra', 'in' => 'query', 'schema' => ['type' => 'string']],
                'ignored',
            ],
        ]);

        $operation = $generator->toArray()['paths']['/users/{id}']['get'];

        self::assertSame('metaId', $operation['operationId']);
        self::assertSame('Meta summary', $operation['summary']);
        self::assertSame('Meta description', $operation['description']);
        self::assertSame(['meta'], $operation['tags']);
        self::assertArrayNotHasKey('deprecated', $operation);
        self::assertSame([['apiKey' => []]], $operation['security']);
        self::assertSame(
            ['required' => false, 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
            $operation['requestBody'],
        );
        self::assertSame('Meta missing', $operation['responses']['404']['description']);
        self::assertSame('Created', $operation['responses']['201']['description']);
        self::assertArrayNotHasKey('400', $operation['responses']);
        self::assertSame('User found', $operation['responses']['200']['description']);

        $parameterNames = [];

        foreach ($operation['parameters'] as $parameter) {
            $parameterNames[] = $parameter['name'];
        }

        self::assertContains('extra', $parameterNames);
        self::assertNotContains('ignored', $parameterNames);
        self::assertSame(4, count($parameterNames));
    }

    public function testInvalidMetadataValuesFallBackToAttributesAndIgnoreInvalidSections(): void
    {
        $generator = new OpenApiGenerator();
        $generator->route('GET', '/users/{id}', [new UserController(), 'show'], [
            'operationId' => '',
            'summary' => 123,
            'description' => [],
            'tags' => 'invalid',
            'deprecated' => 'yes',
            'security' => 'invalid',
            'requestBody' => 'invalid',
            'responses' => 'invalid',
            'parameters' => 'invalid',
        ]);

        $operation = $generator->toArray()['paths']['/users/{id}']['get'];

        self::assertSame('getUser', $operation['operationId']);
        self::assertSame('Get user', $operation['summary']);
        self::assertSame('Returns a single user', $operation['description']);
        self::assertSame(['users'], $operation['tags']);
        self::assertArrayNotHasKey('deprecated', $operation);
        self::assertSame([['bearerAuth' => ['read']]], $operation['security']);
        self::assertArrayNotHasKey('requestBody', $operation);
        self::assertSame([200, 404], array_keys($operation['responses']));
        self::assertCount(3, $operation['parameters']);
    }

    public function testMetadataParametersAreOnlyAddedWhenTheyContainArrayEntries(): void
    {
        $generator = new OpenApiGenerator();
        $generator->route('GET', '/only-ignored-params', null, [
            'parameters' => ['ignored'],
        ]);
        $generator->route('GET', '/manual-params', null, [
            'parameters' => [
                ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']],
                'ignored',
            ],
        ]);

        $data = $generator->toArray();
        self::assertArrayNotHasKey('parameters', $data['paths']['/only-ignored-params']['get']);
        self::assertSame(
            [['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']]],
            $data['paths']['/manual-params']['get']['parameters'],
        );
    }

    public function testTagsAndSecurityFallBackFromMethodToClass(): void
    {
        $controller = new GeneratorFallbackController();
        $generator = new OpenApiGenerator();
        $generator->route('GET', '/tag-method', [$controller, 'methodTagged']);
        $generator->route('GET', '/tag-class', [$controller, 'classTagged']);
        $generator->route('GET', '/method-security', [$controller, 'methodSecurity']);

        $data = $generator->toArray();

        $methodTagged = $data['paths']['/tag-method']['get'];
        self::assertSame(['method-tag'], $methodTagged['tags']);
        self::assertSame([['classAuth' => ['read']]], $methodTagged['security']);

        $classTagged = $data['paths']['/tag-class']['get'];
        self::assertSame(['class-tag'], $classTagged['tags']);
        self::assertSame([['classAuth' => ['read']]], $classTagged['security']);

        $methodSecurity = $data['paths']['/method-security']['get'];
        self::assertSame(['method-tag2'], $methodSecurity['tags']);
        self::assertSame([['methodAuth' => ['write']]], $methodSecurity['security']);
    }

    public function testImplicitDtoBodyAndQueryParametersAreGenerated(): void
    {
        $generator = new OpenApiGenerator();
        $generator->route('GET', '/probe', [new GeneratorFallbackController(), 'implicitDto']);

        $operation = $generator->toArray()['paths']['/probe']['get'];

        self::assertSame(
            ['$ref' => '#/components/schemas/GeneratorProbeDto'],
            $operation['requestBody']['content']['application/json']['schema'],
        );
        self::assertTrue($operation['requestBody']['required']);

        $parameters = [];

        foreach ($operation['parameters'] as $parameter) {
            $parameters[$parameter['name']] = $parameter;
        }

        self::assertSame(
            ['name' => 'limit', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'default' => 5]],
            $parameters['limit'],
        );
    }

    public function testAttributeAndImplicitPathAndQueryParameters(): void
    {
        $generator = new OpenApiGenerator();
        $generator->route('GET', '/items/{id}', [new GeneratorFallbackController(), 'attributeParams']);

        $operation = $generator->toArray()['paths']['/items/{id}']['get'];
        $parameters = [];

        foreach ($operation['parameters'] as $parameter) {
            $parameters[$parameter['name']] = $parameter;
        }

        self::assertSame(
            [
                'name' => 'id',
                'in' => 'path',
                'required' => true,
                'schema' => ['type' => 'integer'],
                'description' => 'Id',
                'deprecated' => true,
            ],
            $parameters['id'],
        );
        self::assertSame(
            ['name' => 'optional', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string', 'default' => 'x']],
            $parameters['optional'],
        );
        self::assertSame(
            ['name' => 'nullable', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string', 'nullable' => true]],
            $parameters['nullable'],
        );
    }

    public function testUnsupportedParameterLocationIsRejected(): void
    {
        $generator = new OpenApiGenerator();
        $generator->route('GET', '/invalid', [new GeneratorFallbackController(), 'invalidParam']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported parameter location "invalid" for parameter "x"');

        $generator->toArray();
    }
}
