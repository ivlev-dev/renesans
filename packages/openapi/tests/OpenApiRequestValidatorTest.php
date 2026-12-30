<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Router;
use Renesans\OpenApi\OpenApiRequestValidator;
use Renesans\OpenApi\Tests\Fixtures\UserController;
use Renesans\OpenApi\Validation\JsonSchemaValidator;

require_once __DIR__ . '/Fixtures/Fixtures.php';

final class OpenApiRequestValidatorTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test API', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Address' => [
                        'type' => 'object',
                        'required' => ['city'],
                        'additionalProperties' => false,
                        'properties' => [
                            'city' => ['type' => 'string', 'minLength' => 2],
                            'zip' => ['type' => 'string', 'pattern' => '^\d{5}$'],
                        ],
                    ],
                    'CreateUser' => [
                        'type' => 'object',
                        'required' => ['name', 'email', 'address'],
                        'additionalProperties' => false,
                        'properties' => [
                            'name' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 50],
                            'email' => ['type' => 'string', 'format' => 'email'],
                            'age' => ['type' => 'integer', 'minimum' => 18, 'maximum' => 120],
                            'role' => ['type' => 'string', 'enum' => ['admin', 'user']],
                            'tags' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                                'maxItems' => 3,
                            ],
                            'address' => ['$ref' => '#/components/schemas/Address'],
                            'nickname' => ['type' => ['string', 'null']],
                            'kind' => [
                                'oneOf' => [
                                    ['type' => 'string', 'enum' => ['a']],
                                    ['type' => 'integer'],
                                ],
                            ],
                        ],
                    ],
                    'User' => [
                        'type' => 'object',
                        'required' => ['id', 'name'],
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'name' => ['type' => 'string'],
                        ],
                    ],
                ],
                'parameters' => [
                    'Limit' => [
                        'name' => 'limit',
                        'in' => 'query',
                        'required' => false,
                        'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    ],
                    'TraceHeader' => [
                        'name' => 'X-Trace',
                        'in' => 'header',
                        'required' => true,
                        'schema' => ['type' => 'string', 'pattern' => '^[a-z0-9-]+$'],
                    ],
                ],
            ],
            'paths' => [
                '/users/{id}' => [
                    'get' => [
                        'operationId' => 'getUser',
                        'parameters' => [
                            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                            ['$ref' => '#/components/parameters/Limit'],
                            ['name' => 'verbose', 'in' => 'query', 'schema' => ['type' => 'boolean']],
                            [
                                'name' => 'tags',
                                'in' => 'query',
                                'style' => 'form',
                                'explode' => true,
                                'schema' => [
                                    'type' => 'array',
                                    'items' => ['type' => 'string'],
                                    'maxItems' => 2,
                                ],
                            ],
                            [
                                'name' => 'X-Ids',
                                'in' => 'header',
                                'style' => 'simple',
                                'schema' => ['type' => 'array', 'items' => ['type' => 'integer']],
                            ],
                            ['$ref' => '#/components/parameters/TraceHeader'],
                            [
                                'name' => 'session',
                                'in' => 'cookie',
                                'required' => true,
                                'schema' => ['type' => 'string', 'minLength' => 3],
                            ],
                        ],
                        'responses' => [
                            '200' => [
                                'description' => 'OK',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/User'],
                                    ],
                                ],
                            ],
                            '404' => ['description' => 'Not found'],
                        ],
                    ],
                ],
                '/users' => [
                    'post' => [
                        'operationId' => 'createUser',
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => ['$ref' => '#/components/schemas/CreateUser'],
                                ],
                            ],
                        ],
                        'responses' => [
                            '201' => [
                                'description' => 'Created',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/User'],
                                    ],
                                ],
                            ],
                            '422' => ['description' => 'Invalid'],
                        ],
                    ],
                ],
                '/categories/{category}' => [
                    'get' => [
                        'operationId' => 'category',
                        'parameters' => [
                            [
                                'name' => 'category',
                                'in' => 'path',
                                'required' => true,
                                'schema' => ['type' => 'string', 'enum' => ['books', 'toys']],
                            ],
                        ],
                        'responses' => ['200' => ['description' => 'OK']],
                    ],
                ],
            ],
        ];
    }

    private function validator(): OpenApiRequestValidator
    {
        return OpenApiRequestValidator::fromArray($this->document());
    }

    /**
     * @param array<string, string> $headers
     */
    private function validGetRequest(string $uri = 'http://localhost/users/42?limit=10&verbose=true&tags=a&tags=b', array $headers = []): ServerRequest
    {
        return new ServerRequest(
            'GET',
            $uri,
            $headers + ['X-Trace' => 'trace-1', 'Cookie' => 'session=abcdef'],
        );
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function postRequest(array|string $body, array $headers = []): ServerRequest
    {
        $raw = is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR);

        return new ServerRequest(
            'POST',
            'http://localhost/users',
            $headers + ['Content-Type' => 'application/json'],
            $raw,
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function validBody(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Ivan',
            'email' => 'ivan@example.com',
            'age' => 30,
            'role' => 'user',
            'tags' => ['a', 'b'],
            'address' => ['city' => 'Moscow', 'zip' => '12345'],
            'nickname' => null,
            'kind' => 'a',
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function errorsByField(\Renesans\OpenApi\Validation\RequestValidationResult $result): array
    {
        return $result->errorsByField();
    }

    #[Test]
    public function validRequestWithPathQueryHeaderCookieAndArraysPasses(): void
    {
        $validator = $this->validator();
        $request = $this->validGetRequest('http://localhost/users/42?limit=10&verbose=true&tags=a&tags=b', [
            'X-Trace' => 'trace-1',
            'X-Ids' => '1, 2, 3',
            'Cookie' => 'session=abcdef',
        ]);

        $result = $validator->validate($request);

        self::assertTrue($result->matched);
        self::assertTrue($result->isValid(), json_encode($result->errors, JSON_THROW_ON_ERROR));
        self::assertSame('getUser', $result->operationId);
        self::assertSame('/users/{id}', $result->pathTemplate);
        self::assertSame([], $result->errorsByField());
        self::assertSame($request, $result->request);
    }

    #[Test]
    public function queryParamsAlsoWorkFromWithQueryParamsAndParsedBody(): void
    {
        $validator = $this->validator();
        $request = (new ServerRequest('GET', 'http://localhost/users/42', [
            'X-Trace' => 'trace-1',
        ]))->withQueryParams(['limit' => '5', 'verbose' => 'false', 'tags' => ['x', 'y']])
            ->withCookieParams(['session' => 'abcdef']);

        $result = $validator->validate($request);

        self::assertTrue($result->isValid(), json_encode($result->errors, JSON_THROW_ON_ERROR));

        $post = (new ServerRequest('POST', 'http://localhost/users'))->withParsedBody($this->validBody());
        $postResult = $validator->validate($post);

        self::assertTrue($postResult->isValid(), json_encode($postResult->errors, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function invalidPathQueryHeaderCookieParameterTypesAreReported(): void
    {
        $validator = $this->validator();
        $request = new ServerRequest(
            'GET',
            'http://localhost/users/abc?limit=0&verbose=maybe&tags=a&tags=b&tags=c',
            ['Cookie' => 'session=ab'],
        );

        $result = $validator->validate($request);

        self::assertTrue($result->matched);
        self::assertFalse($result->isValid());
        $errors = $this->errorsByField($result);

        self::assertArrayHasKey('path.id', $errors);
        self::assertArrayHasKey('query.limit', $errors);
        self::assertArrayHasKey('query.verbose', $errors);
        self::assertArrayHasKey('query.tags', $errors);
        self::assertArrayHasKey('header.X-Trace', $errors);
        self::assertArrayHasKey('cookie.session', $errors);

        $pointers = [];

        foreach ($result->errors as $error) {
            $pointers[] = $error->pointer;
        }

        self::assertContains('/path/id', $pointers);
        self::assertContains('/query/limit', $pointers);
        self::assertContains('/header/X-Trace', $pointers);
        self::assertContains('/cookie/session', $pointers);
    }

    #[Test]
    public function invalidHeaderArrayItemAndPathEnumFail(): void
    {
        $validator = $this->validator();
        $result = $validator->validate($this->validGetRequest(
            'http://localhost/users/42',
            ['X-Trace' => 'trace-1', 'X-Ids' => '1, oops', 'Cookie' => 'session=abcdef'],
        ));

        self::assertFalse($result->isValid());
        self::assertArrayHasKey('header.X-Ids.1', $this->errorsByField($result));

        $category = $validator->validate(new ServerRequest(
            'GET',
            'http://localhost/categories/games',
            ['Cookie' => 'session=abcdef'],
        ));

        self::assertFalse($category->isValid());
        self::assertArrayHasKey('path.category', $this->errorsByField($category));
    }

    #[Test]
    public function invalidNestedJsonBodyReportsPointersAndFields(): void
    {
        $validator = $this->validator();
        $request = $this->postRequest([
            'name' => 'A',
            'email' => 'not-an-email',
            'age' => 17,
            'role' => 'root',
            'tags' => ['a', 'b', 'c', 'd'],
            'address' => ['city' => 'X', 'zip' => '12', 'extra' => true],
            'kind' => 'b',
            'unexpected' => true,
        ]);

        $result = $validator->validate($request);

        self::assertFalse($result->isValid());
        $errors = $this->errorsByField($result);

        self::assertArrayHasKey('body.name', $errors);
        self::assertArrayHasKey('body.email', $errors);
        self::assertArrayHasKey('body.age', $errors);
        self::assertArrayHasKey('body.role', $errors);
        self::assertArrayHasKey('body.tags', $errors);
        self::assertArrayHasKey('body.address.city', $errors);
        self::assertArrayHasKey('body.address.zip', $errors);
        self::assertArrayHasKey('body.address.extra', $errors);
        self::assertArrayHasKey('body.kind', $errors);
        self::assertArrayHasKey('body.unexpected', $errors);

        $byPointer = [];

        foreach ($result->errors as $error) {
            $byPointer[$error->pointer][] = $error->message;
        }

        self::assertArrayHasKey('/body/address/city', $byPointer);
        self::assertArrayHasKey('/body/address/extra', $byPointer);
        self::assertArrayHasKey('/body/unexpected', $byPointer);
    }

    #[Test]
    public function validJsonBodyWithRefsNullableAndOneOfPasses(): void
    {
        $validator = $this->validator();
        $result = $validator->validate($this->postRequest($this->validBody()));

        self::assertTrue($result->isValid(), json_encode($result->errors, JSON_THROW_ON_ERROR));

        $resultIntKind = $validator->validate($this->postRequest($this->validBody(['kind' => 7])));
        self::assertTrue($resultIntKind->isValid(), json_encode($resultIntKind->errors, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function missingRequiredBodyInvalidJsonAndWrongContentTypeFail(): void
    {
        $validator = $this->validator();

        $missing = $validator->validate($this->postRequest(''));
        self::assertFalse($missing->isValid());
        self::assertArrayHasKey('body', $this->errorsByField($missing));

        $invalidJson = $validator->validate($this->postRequest('{"name": '));
        self::assertFalse($invalidJson->isValid());
        self::assertStringContainsString('not valid JSON', implode(' ', $this->errorsByField($invalidJson)['body'] ?? []));

        $wrongType = $validator->validate($this->postRequest(
            json_encode($this->validBody(), JSON_THROW_ON_ERROR),
            ['Content-Type' => 'text/plain'],
        ));
        self::assertFalse($wrongType->isValid());
        self::assertArrayHasKey('header.content-type', $this->errorsByField($wrongType));

        $missingRequiredFields = $validator->validate($this->postRequest(['email' => 'not-an-email']));
        self::assertFalse($missingRequiredFields->isValid());
        $fields = $this->errorsByField($missingRequiredFields);
        self::assertArrayHasKey('body.name', $fields);
        self::assertArrayHasKey('body.address', $fields);
    }

    #[Test]
    public function requestBodyStreamPositionIsPreservedAfterValidation(): void
    {
        $validator = $this->validator();
        $request = $this->postRequest($this->validBody());

        $result = $validator->validate($request);

        self::assertTrue($result->isValid());
        self::assertSame(0, $request->getBody()->tell());
        $contents = $request->getBody()->getContents();
        self::assertStringContainsString('"Ivan"', $contents);
    }

    #[Test]
    public function duplicateScalarQueryParametersAreRejected(): void
    {
        $validator = $this->validator();

        $duplicateLimit = $validator->validate(
            $this->validGetRequest('http://localhost/users/42?limit=1&limit=invalid'),
        );
        self::assertFalse($duplicateLimit->isValid());
        self::assertArrayHasKey('query.limit', $duplicateLimit->errorsByField());

        $duplicateVerbose = $validator->validate(
            $this->validGetRequest('http://localhost/users/42?verbose=true&verbose=maybe'),
        );
        self::assertFalse($duplicateVerbose->isValid());
        self::assertArrayHasKey('query.verbose', $duplicateVerbose->errorsByField());

        $arrayValues = $validator->validate(
            $this->validGetRequest('http://localhost/users/42?tags=a&tags=b'),
        );
        self::assertTrue($arrayValues->isValid(), json_encode($arrayValues->errors, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function normalizedQueryParamsTakePrecedenceOverRawQueryString(): void
    {
        $validator = $this->validator();
        $request = (new ServerRequest('GET', 'http://localhost/users/42?limit=invalid', [
            'X-Trace' => 'trace-1',
        ]))->withQueryParams([
                'limit' => '5',
                'verbose' => 'true',
                'tags' => ['a', 'b'],
            ])
            ->withCookieParams(['session' => 'abcdef']);

        $result = $validator->validate($request);

        self::assertTrue($result->isValid(), json_encode($result->errors, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function jsonSchemaPatternFailsClosedForInvalidRegexAndInvalidUtf8(): void
    {
        $validator = new JsonSchemaValidator([]);

        $invalidPattern = $validator->validate('abc', [
            'type' => 'string',
            'pattern' => '[',
        ], '/body', 'body');
        self::assertNotEmpty($invalidPattern);

        $invalidUtf8 = $validator->validate("bad\xFF", [
            'type' => 'string',
            'pattern' => '^.*$',
        ], '/body', 'body');
        self::assertNotEmpty($invalidUtf8);
    }

    #[Test]
    public function unmatchedPathOrMethodIsSkippedAsNotMatched(): void
    {
        $validator = $this->validator();

        $unknownPath = $validator->validate(new ServerRequest('GET', 'http://localhost/unknown'));
        self::assertFalse($unknownPath->matched);
        self::assertTrue($unknownPath->isValid());

        $unknownMethod = $validator->validate(new ServerRequest('DELETE', 'http://localhost/users/42'));
        self::assertFalse($unknownMethod->matched);
        self::assertTrue($unknownMethod->isValid());
    }

    #[Test]
    public function responseValidationHappyAndErrorCases(): void
    {
        $validator = $this->validator();
        $request = $this->validGetRequest();

        $ok = new Response(
            200,
            ['Content-Type' => 'application/json; charset=utf-8'],
            '{"id":42,"name":"Ivan"}',
        );
        $okResult = $validator->validateResponse($request, $ok);
        self::assertTrue($okResult->isValid(), json_encode($okResult->errors, JSON_THROW_ON_ERROR));
        self::assertSame(0, $ok->getBody()->tell());
        self::assertSame('{"id":42,"name":"Ivan"}', $ok->getBody()->getContents());

        $bad = new Response(200, ['Content-Type' => 'application/json'], '{"id":"42"}');
        $badResult = $validator->validateResponse($request, $bad);
        self::assertFalse($badResult->isValid());
        $fields = $badResult->errorsByField();
        self::assertArrayHasKey('response.id', $fields);
        self::assertArrayHasKey('response.name', $fields);

        $undocumented = new Response(418, ['Content-Type' => 'application/json'], '{}');
        $undocumentedResult = $validator->validateResponse($request, $undocumented);
        self::assertFalse($undocumentedResult->isValid());
        self::assertArrayHasKey('response.status', $undocumentedResult->errorsByField());

        $binary = new Response(200, ['Content-Type' => 'image/png'], "\x89PNG");
        $binaryResult = $validator->validateResponse($request, $binary);
        self::assertFalse($binaryResult->isValid());
        self::assertArrayHasKey('response.content-type', $binaryResult->errorsByField());

        $notJson = new Response(200, ['Content-Type' => 'application/json'], 'not-json');
        $notJsonResult = $validator->validateResponse($request, $notJson);
        self::assertFalse($notJsonResult->isValid());
        self::assertArrayHasKey('response', $notJsonResult->errorsByField());
    }

    #[Test]
    public function jsonSchemaValidatorSupportsCombinatorsAndFormatsDirectly(): void
    {
        $validator = new JsonSchemaValidator([
            'components' => [
                'schemas' => [
                    'Base' => ['type' => 'object', 'required' => ['a']],
                ],
            ],
        ]);

        $schema = [
            'allOf' => [
                ['$ref' => '#/components/schemas/Base'],
                [
                    'type' => 'object',
                    'properties' => [
                        'b' => ['type' => 'string', 'format' => 'uuid'],
                        'c' => ['type' => 'number', 'multipleOf' => 0.5],
                        'd' => ['type' => 'array', 'uniqueItems' => true],
                    ],
                ],
            ],
            'anyOf' => [
                ['properties' => ['b' => ['const' => 'x']]],
                ['required' => ['c']],
            ],
            'not' => ['type' => 'string'],
        ];

        $valid = $validator->validate(
            ['a' => 1, 'b' => '550e8400-e29b-41d4-a716-446655440000', 'c' => 1.5, 'd' => [1, 2]],
            $schema,
            '/body',
            'body',
        );
        self::assertSame([], array_map(static fn ($error) => $error->message, $valid));

        $invalid = $validator->validate(
            ['b' => 'not-uuid', 'c' => 1.3, 'd' => [1, 1]],
            $schema,
            '/body',
            'body',
        );
        self::assertNotEmpty($invalid);
        $fields = array_map(static fn ($error) => $error->field, $invalid);
        self::assertContains('body.a', $fields);
        self::assertContains('body.b', $fields);
        self::assertContains('body.c', $fields);
        self::assertContains('body.d', $fields);
    }

    #[Test]
    public function generatorFromRouterIsUsedForValidation(): void
    {
        $router = new Router();
        $controller = new UserController();
        $router->get('/users/{id}', [$controller, 'show']);
        $router->post('/users', [$controller, 'create']);

        $validator = OpenApiRequestValidator::fromRouter($router);

        $valid = $validator->validate(new ServerRequest(
            'GET',
            'http://localhost/users/42?include=profile',
            ['X-Trace' => 'trace-1'],
        ));
        self::assertTrue($valid->matched);
        self::assertTrue($valid->isValid(), json_encode($valid->errors, JSON_THROW_ON_ERROR));
        self::assertSame('getUser', $valid->operationId);

        $invalid = $validator->validate(new ServerRequest('GET', 'http://localhost/users/abc'));
        self::assertFalse($invalid->isValid());
        self::assertArrayHasKey('path.id', $invalid->errorsByField());

        $badBody = $validator->validate(new ServerRequest(
            'POST',
            'http://localhost/users',
            ['Content-Type' => 'application/json'],
            json_encode(['name' => 'Ivan', 'email' => 'bad'], JSON_THROW_ON_ERROR),
        ));
        self::assertFalse($badBody->isValid());
        self::assertArrayHasKey('body.email', $badBody->errorsByField());

        $goodBody = $validator->validate(new ServerRequest(
            'POST',
            'http://localhost/users',
            ['Content-Type' => 'application/json'],
            json_encode(['name' => 'Ivan', 'email' => 'ivan@example.com'], JSON_THROW_ON_ERROR),
        ));
        self::assertTrue($goodBody->isValid(), json_encode($goodBody->errors, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function jsonFileDocumentIsLoadedAndCached(): void
    {
        $base = sys_get_temp_dir() . '/renesans-openapi-test-' . bin2hex(random_bytes(6));
        $cacheDir = $base . '/cache';
        mkdir($cacheDir, 0777, true);
        $file = $base . '/openapi.json';

        try {
            file_put_contents($file, json_encode($this->document(), JSON_THROW_ON_ERROR));

            $validator = OpenApiRequestValidator::fromJsonFile($file, $cacheDir);
            $result = $validator->validate($this->validGetRequest());
            self::assertTrue($result->isValid(), json_encode($result->errors, JSON_THROW_ON_ERROR));

            $cacheFiles = glob($cacheDir . '/openapi-*.json');
            self::assertIsArray($cacheFiles);
            self::assertCount(1, $cacheFiles);
            self::assertSame(0600, fileperms($cacheFiles[0]) & 0777);
            self::assertSame(0700, fileperms($cacheDir) & 0777);
            $cachedRaw = file_get_contents($cacheFiles[0]);
            self::assertIsString($cachedRaw);
            self::assertStringNotContainsString('<?php', $cachedRaw);
            self::assertIsArray(json_decode($cachedRaw, true, 512, JSON_THROW_ON_ERROR));

            $cached = OpenApiRequestValidator::fromJsonFile($file, $cacheDir);
            self::assertTrue($cached->validate($this->validGetRequest())->isValid());
            self::assertSame('Test API', $cached->document()['info']['title'] ?? null);
        } finally {
            if (is_file($file)) {
                unlink($file);
            }

            $cacheFiles = glob($cacheDir . '/*');
            if (is_array($cacheFiles)) {
                foreach ($cacheFiles as $cacheFile) {
                    if (is_file($cacheFile)) {
                        unlink($cacheFile);
                    }
                }
            }

            if (is_dir($cacheDir)) {
                rmdir($cacheDir);
            }

            if (is_dir($base)) {
                rmdir($base);
            }
        }
    }

    #[Test]
    public function compiledCacheIsInvalidatedBySourceHashEvenWithSameMtime(): void
    {
        $base = sys_get_temp_dir() . '/renesans-openapi-test-' . bin2hex(random_bytes(6));
        $cacheDir = $base . '/cache';
        mkdir($base, 0777, true);
        $file = $base . '/openapi.json';
        $document = $this->document();
        $document['info']['title'] = 'First title';

        try {
            file_put_contents($file, json_encode($document, JSON_THROW_ON_ERROR));
            $mtime = (int) filemtime($file);
            $first = OpenApiRequestValidator::fromJsonFile($file, $cacheDir);
            self::assertSame('First title', $first->document()['info']['title'] ?? null);

            $document['info']['title'] = 'Second title';
            file_put_contents($file, json_encode($document, JSON_THROW_ON_ERROR));
            touch($file, $mtime);
            clearstatcache(true, $file);

            $second = OpenApiRequestValidator::fromJsonFile($file, $cacheDir);
            self::assertSame('Second title', $second->document()['info']['title'] ?? null);
        } finally {
            if (is_link($cacheDir . '/attacker.json')) {
                unlink($cacheDir . '/attacker.json');
            }
            if (is_dir($cacheDir)) {
                foreach (glob($cacheDir . '/*') ?: [] as $entry) {
                    if (is_file($entry) || is_link($entry)) {
                        unlink($entry);
                    }
                }
                rmdir($cacheDir);
            }
            if (is_file($file)) {
                unlink($file);
            }
            if (is_dir($base)) {
                rmdir($base);
            }
        }
    }

    #[Test]
    public function compiledCacheRejectsSymlinkedCacheFiles(): void
    {
        $base = sys_get_temp_dir() . '/renesans-openapi-test-' . bin2hex(random_bytes(6));
        $cacheDir = $base . '/cache';
        mkdir($base, 0777, true);
        $file = $base . '/openapi.json';
        $document = $this->document();
        $document['info']['title'] = 'Real title';
        $cacheFile = null;

        try {
            file_put_contents($file, json_encode($document, JSON_THROW_ON_ERROR));
            $validator = OpenApiRequestValidator::fromJsonFile($file, $cacheDir);
            self::assertSame('Real title', $validator->document()['info']['title'] ?? null);
            $real = realpath($file);
            self::assertNotFalse($real);
            $cacheFile = $cacheDir . '/openapi-' . sha1($real) . '.json';
            self::assertFileExists($cacheFile);

            $attacker = $cacheDir . '/attacker.json';
            file_put_contents($attacker, json_encode([
                'format' => 1,
                'sourceSha256' => hash('sha256', (string) file_get_contents($file)),
                'document' => [
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'PWNED', 'version' => '1.0.0'],
                    'paths' => [],
                ],
            ], JSON_THROW_ON_ERROR));
            unlink($cacheFile);
            self::assertTrue(symlink($attacker, $cacheFile));

            $reloaded = OpenApiRequestValidator::fromJsonFile($file, $cacheDir);
            self::assertSame('Real title', $reloaded->document()['info']['title'] ?? null);
        } finally {
            if (is_link($cacheDir . '/attacker.json')) {
                unlink($cacheDir . '/attacker.json');
            }
            if (is_dir($cacheDir)) {
                foreach (glob($cacheDir . '/*') ?: [] as $entry) {
                    if (is_file($entry) || is_link($entry)) {
                        unlink($entry);
                    }
                }
                rmdir($cacheDir);
            }
            if (is_link($file)) {
                unlink($file);
            } elseif (is_file($file)) {
                unlink($file);
            }
            if (is_dir($base)) {
                rmdir($base);
            }
        }
    }
}
