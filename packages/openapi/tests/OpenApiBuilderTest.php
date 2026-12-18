<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Renesans\OpenApi\Document;
use Renesans\OpenApi\OpenApiBuilder;
use Renesans\OpenApi\SecurityScheme;

final class OpenApiBuilderTest extends TestCase
{
    public function testBuilderBuildsDocumentWithMetadataAndJson(): void
    {
        $builder = new OpenApiBuilder('Initial', '0.1.0');
        $builder
            ->info('My API', '1.2.3', 'Описание API')
            ->server('https://api.example.com', 'Production')
            ->tag('users', 'Users operations')
            ->securityScheme('apiKey', SecurityScheme::apiKey('X-API-Key'))
            ->securityScheme('bearer', SecurityScheme::bearer('JWT'))
            ->securityScheme('basic', SecurityScheme::basic('Basic auth'))
            ->securityScheme('oauth', SecurityScheme::oauth2([
                'clientCredentials' => [
                    'tokenUrl' => '/oauth/token',
                    'scopes' => ['read' => 'Read access'],
                ],
            ], 'OAuth2'))
            ->securityScheme('oidc', SecurityScheme::oidc('https://id.example.com/.well-known/openid-configuration'))
            ->defaultSecurity([['bearer' => []]])
            ->schema('Extra', [
                'type' => 'object',
                'properties' => ['x' => ['type' => 'string']],
            ])
            ->componentResponse('NotFound', ['description' => 'Not found'])
            ->componentParameter('Page', [
                'name' => 'page',
                'in' => 'query',
                'schema' => ['type' => 'integer'],
            ])
            ->path('/users', 'GET', [
                'operationId' => 'listUsers',
                'responses' => ['200' => ['description' => 'OK']],
            ])
            ->operation('POST', '/users', [
                'operationId' => 'createUser',
                'responses' => ['201' => ['description' => 'Created']],
            ]);

        self::assertTrue($builder->hasComponentSchema('Extra'));
        self::assertSame(
            ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]],
            $builder->componentSchemas()['Extra'],
        );
        self::assertArrayHasKey('/users', $builder->paths());

        $document = $builder->build();
        self::assertInstanceOf(Document::class, $document);
        self::assertSame('3.1.0', $document->getOpenApiVersion());

        $data = $document->toArray();
        self::assertSame('3.1.0', $data['openapi']);
        self::assertSame('My API', $data['info']['title']);
        self::assertSame('1.2.3', $data['info']['version']);
        self::assertSame('Описание API', $data['info']['description']);
        self::assertSame([['url' => 'https://api.example.com', 'description' => 'Production']], $data['servers']);
        self::assertSame([['name' => 'users', 'description' => 'Users operations']], $data['tags']);
        self::assertSame([['bearer' => []]], $data['security']);

        self::assertSame('apiKey', $data['components']['securitySchemes']['apiKey']['type']);
        self::assertSame('X-API-Key', $data['components']['securitySchemes']['apiKey']['name']);
        self::assertSame('header', $data['components']['securitySchemes']['apiKey']['in']);
        self::assertArrayNotHasKey('description', $data['components']['securitySchemes']['apiKey']);
        self::assertSame('http', $data['components']['securitySchemes']['bearer']['type']);
        self::assertSame('bearer', $data['components']['securitySchemes']['bearer']['scheme']);
        self::assertSame('JWT', $data['components']['securitySchemes']['bearer']['bearerFormat']);
        self::assertSame('basic', $data['components']['securitySchemes']['basic']['scheme']);
        self::assertSame('oauth2', $data['components']['securitySchemes']['oauth']['type']);
        self::assertSame('/oauth/token', $data['components']['securitySchemes']['oauth']['flows']['clientCredentials']['tokenUrl']);
        self::assertSame('openIdConnect', $data['components']['securitySchemes']['oidc']['type']);
        self::assertSame(
            'https://id.example.com/.well-known/openid-configuration',
            $data['components']['securitySchemes']['oidc']['openIdConnectUrl'],
        );

        self::assertSame(
            ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]],
            $data['components']['schemas']['Extra'],
        );
        self::assertSame(['description' => 'Not found'], $data['components']['responses']['NotFound']);
        self::assertSame('page', $data['components']['parameters']['Page']['name']);
        self::assertArrayHasKey('get', $data['paths']['/users']);
        self::assertArrayHasKey('post', $data['paths']['/users']);
        self::assertSame('listUsers', $data['paths']['/users']['get']['operationId']);
        self::assertSame('createUser', $data['paths']['/users']['post']['operationId']);

        self::assertSame($data, $builder->toArray());
        self::assertSame(json_decode($builder->toJson(), true, 512, JSON_THROW_ON_ERROR), $data);
    }

    public function testJsonIsDeterministicPrettyUnicodeAndSlashPreserving(): void
    {
        $builder = new OpenApiBuilder('Тест', '1.0.0', 'Привет');
        $builder->path('/путь', 'GET', [
            'operationId' => 'unicodePath',
            'responses' => ['200' => ['description' => 'Успех']],
        ]);

        $first = $builder->toJson();
        $second = $builder->toJson();

        self::assertSame($first, $second);
        self::assertStringContainsString("    \"openapi\": \"3.1.0\"", $first);
        self::assertStringContainsString('"title": "Тест"', $first);
        self::assertStringContainsString('"description": "Привет"', $first);
        self::assertStringContainsString('"operationId": "unicodePath"', $first);
    }

    public function testJsonKeepsSlashesUnescaped(): void
    {
        $builder = new OpenApiBuilder('API', '1.0.0');
        $builder->server('https://example.com/api');

        $json = $builder->toJson();

        self::assertStringContainsString('https://example.com/api', $json);
        self::assertStringNotContainsString('https:\/\/example.com\/api', $json);
    }

    public function testJsonFlagsCanBeOverridden(): void
    {
        $builder = new OpenApiBuilder('API', '1.0.0');
        $json = $builder->toJson(JSON_UNESCAPED_UNICODE);

        self::assertStringNotContainsString("\n", $json);
        self::assertIsArray(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
    }

    public function testDocumentJsonSerialize(): void
    {
        $document = new Document(['openapi' => '3.1.0']);
        self::assertSame(['openapi' => '3.1.0'], $document->jsonSerialize());
        self::assertSame('3.1.0', $document->getOpenApiVersion());
        self::assertSame(
            ['openapi' => '3.1.0'],
            json_decode((string) json_encode($document), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testInvalidSecuritySchemeArguments(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SecurityScheme::apiKey('');
    }

    public function testInvalidApiKeyLocation(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SecurityScheme::apiKey('key', 'body');
    }

    public function testInvalidOAuth2Flows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SecurityScheme::oauth2([]);
    }

    public function testInvalidOidcUrl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SecurityScheme::oidc('');
    }

    public function testInvalidInfoAndPathArguments(): void
    {
        $builder = new OpenApiBuilder();

        try {
            $builder->info('', '1.0.0');
            self::fail('Expected exception for empty title');
        } catch (InvalidArgumentException) {
        }

        $this->expectException(InvalidArgumentException::class);
        $builder->path('invalid', 'GET', []);
    }
}
