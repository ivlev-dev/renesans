<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\AbstractLogger;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\MiddlewareDispatcher;
use Renesans\Http\Router;
use Renesans\OpenApi\OpenApiGenerator;
use Renesans\OpenApi\OpenApiRequestValidator;
use Renesans\OpenApi\OpenApiValidationMiddleware;
use Renesans\OpenApi\OpenApiValidationOptions;
use Renesans\OpenApi\Tests\Fixtures\UserController;
use Renesans\OpenApi\Validation\RequestValidationResult;

require_once __DIR__ . '/Fixtures/Fixtures.php';

final class OpenApiValidationMiddlewareTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Middleware API', 'version' => '1.0.0'],
            'components' => [
                'schemas' => [
                    'Item' => [
                        'type' => 'object',
                        'required' => ['id', 'name'],
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'name' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
            'paths' => [
                '/items/{id}' => [
                    'get' => [
                        'operationId' => 'getItem',
                        'parameters' => [
                            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                            ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1]],
                            ['name' => 'X-Token', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string', 'minLength' => 3]],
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
                '/items' => [
                    'post' => [
                        'operationId' => 'createItem',
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'required' => ['name'],
                                        'properties' => ['name' => ['type' => 'string', 'minLength' => 2]],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => [
                            '201' => [
                                'description' => 'Created',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/Item'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                '/admin/{id}' => [
                    'get' => [
                        'operationId' => 'adminItem',
                        'parameters' => [
                            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ],
                        'responses' => [
                            '200' => ['description' => 'OK'],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param callable(ServerRequestInterface): ResponseInterface $handler
     */
    private function dispatch(OpenApiValidationMiddleware $middleware, ServerRequestInterface $request, callable $handler): ResponseInterface
    {
        return (new MiddlewareDispatcher($handler))->withMiddleware($middleware)->handle($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    #[Test]
    public function invalidRequestReturnsProblemDetailsAndDoesNotCallHandler(): void
    {
        $middleware = new OpenApiValidationMiddleware($this->document());
        $called = false;
        $handler = static function () use (&$called): ResponseInterface {
            $called = true;

            return new Response(200);
        };

        $response = $this->dispatch(
            $middleware,
            new ServerRequest('GET', 'http://localhost/items/abc?limit=0'),
            $handler,
        );

        self::assertFalse($called);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $payload = $this->decode($response);
        self::assertSame(400, $payload['status']);
        self::assertSame('Request validation failed', $payload['detail']);
        self::assertArrayHasKey('errors', $payload);
        self::assertIsArray($payload['errors']);
        self::assertArrayHasKey('path.id', $payload['errors']);
        self::assertArrayHasKey('query.limit', $payload['errors']);
        self::assertArrayHasKey('header.X-Token', $payload['errors']);
    }

    #[Test]
    public function validRequestCallsHandlerAndRestoresBody(): void
    {
        $middleware = new OpenApiValidationMiddleware($this->document());
        $seenRequest = null;
        $handler = static function (ServerRequestInterface $request) use (&$seenRequest): ResponseInterface {
            $seenRequest = $request;

            return new Response(201, ['Content-Type' => 'application/json'], '{"id":1,"name":"x"}');
        };

        $validGet = $this->dispatch(
            $middleware,
            new ServerRequest('GET', 'http://localhost/items/5?limit=2', ['X-Token' => 'secret']),
            $handler,
        );
        self::assertSame(201, $validGet->getStatusCode());
        self::assertInstanceOf(ServerRequestInterface::class, $seenRequest);

        $postRequest = new ServerRequest(
            'POST',
            'http://localhost/items',
            ['Content-Type' => 'application/json'],
            '{"name":"Widget"}',
        );
        $validPost = $this->dispatch($middleware, $postRequest, $handler);
        self::assertSame(201, $validPost->getStatusCode());
        self::assertSame('{"name":"Widget"}', (string) $postRequest->getBody());
    }

    #[Test]
    public function customStatusAndFailureHandlerAreSupported(): void
    {
        $middleware = new OpenApiValidationMiddleware(
            $this->document(),
            new OpenApiValidationOptions(statusCode: 422),
        );
        $response = $this->dispatch(
            $middleware,
            new ServerRequest('GET', 'http://localhost/items/abc', ['X-Token' => 'secret']),
            static fn (): ResponseInterface => new Response(200),
        );
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));

        $custom = new OpenApiValidationMiddleware(
            $this->document(),
            new OpenApiValidationOptions(
                statusCode: 422,
                failureHandler: static function (RequestValidationResult $result): ResponseInterface {
                    return new Response(499, ['X-Custom' => 'yes'], (string) count($result->errors));
                },
            ),
        );
        $customResponse = $this->dispatch(
            $custom,
            new ServerRequest('GET', 'http://localhost/items/abc', ['X-Token' => 'secret']),
            static fn (): ResponseInterface => new Response(200),
        );
        self::assertSame(499, $customResponse->getStatusCode());
        self::assertSame('yes', $customResponse->getHeaderLine('X-Custom'));
        self::assertNotSame('0', (string) $customResponse->getBody());
    }

    #[Test]
    public function logModePassesInvalidRequestAndLogsWarning(): void
    {
        $logger = new class () extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<array-key, mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [
                    'level' => $level,
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }
        };

        $middleware = new OpenApiValidationMiddleware(
            $this->document(),
            OpenApiValidationOptions::fromArray(['mode' => 'log']),
            $logger,
        );

        $called = false;
        $response = $this->dispatch(
            $middleware,
            new ServerRequest('GET', 'http://localhost/items/abc', ['X-Token' => 'secret']),
            static function () use (&$called): ResponseInterface {
                $called = true;

                return new Response(200, ['Content-Type' => 'text/plain'], 'passed');
            },
        );

        self::assertTrue($called);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('passed', (string) $response->getBody());
        self::assertNotEmpty($logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertSame('OpenAPI request validation failed', $logger->records[0]['message']);
        $context = $logger->records[0]['context'];
        self::assertArrayHasKey('errors', $context);
        self::assertIsArray($context['errors']);
        self::assertNotEmpty($context['errors']);
    }

    #[Test]
    public function ignorePathsAndIgnoreMethodsBypassValidation(): void
    {
        $middleware = new OpenApiValidationMiddleware(
            $this->document(),
            new OpenApiValidationOptions(
                ignorePaths: ['/admin/*'],
                ignoreMethods: ['OPTIONS'],
            ),
        );
        $called = 0;
        $handler = static function () use (&$called): ResponseInterface {
            $called++;

            return new Response(200, ['Content-Type' => 'text/plain'], 'bypassed');
        };

        $ignoredPath = $this->dispatch(
            $middleware,
            new ServerRequest('GET', 'http://localhost/admin/not-an-int'),
            $handler,
        );
        self::assertSame(200, $ignoredPath->getStatusCode());
        self::assertSame(1, $called);

        $ignoredMethod = $this->dispatch(
            $middleware,
            new ServerRequest('OPTIONS', 'http://localhost/items/abc'),
            $handler,
        );
        self::assertSame(200, $ignoredMethod->getStatusCode());
        self::assertSame(2, $called);

        $validated = $this->dispatch(
            $middleware,
            new ServerRequest('GET', 'http://localhost/items/abc?limit=0'),
            $handler,
        );
        self::assertSame(400, $validated->getStatusCode());
        self::assertSame(2, $called);
    }

    #[Test]
    public function middlewareCanBeBuiltFromRouterGenerator(): void
    {
        $router = new Router();
        $constructor = new UserController();
        $router->get('/users/{id}', [$constructor, 'show']);

        $middleware = new OpenApiValidationMiddleware(OpenApiGenerator::fromRouter($router));
        $called = new \stdClass();
        $called->value = false;
        $handler = static function () use ($called): ResponseInterface {
            $called->value = true;

            return new Response(200, ['Content-Type' => 'application/json'], '{"id":1,"name":"Ivan"}');
        };

        $invalid = $this->dispatch(
            $middleware,
            new ServerRequest('GET', 'http://localhost/users/abc'),
            $handler,
        );
        self::assertSame(400, $invalid->getStatusCode());
        self::assertFalse($called->value);

        $valid = $this->dispatch(
            $middleware,
            new ServerRequest('GET', 'http://localhost/users/42?include=profile', ['X-Trace' => 'trace-1']),
            $handler,
        );
        self::assertSame(200, $valid->getStatusCode());
        self::assertTrue($called->value);
    }

    #[Test]
    public function responseValidationHappyErrorLogAndStreamingCases(): void
    {
        $middleware = new OpenApiValidationMiddleware(
            $this->document(),
            new OpenApiValidationOptions(validateResponse: true),
        );
        $request = new ServerRequest('GET', 'http://localhost/items/5', ['X-Token' => 'secret']);

        $happy = $this->dispatch($middleware, $request, static function (): ResponseInterface {
            return new Response(200, ['Content-Type' => 'application/json'], '{"id":5,"name":"Widget"}');
        });
        self::assertSame(200, $happy->getStatusCode());
        self::assertSame('{"id":5,"name":"Widget"}', (string) $happy->getBody());

        $bad = $this->dispatch($middleware, $request, static function (): ResponseInterface {
            return new Response(200, ['Content-Type' => 'application/json'], '{"id":"bad"}');
        });
        self::assertSame(500, $bad->getStatusCode());
        self::assertSame('application/problem+json', $bad->getHeaderLine('Content-Type'));
        $payload = $this->decode($bad);
        self::assertSame('Internal Server Error', $payload['detail']);
        self::assertArrayNotHasKey('errors', $payload);
        self::assertStringNotContainsString('response.id', (string) $bad->getBody());
        self::assertStringNotContainsString('response.name', (string) $bad->getBody());

        $undocumented = $this->dispatch($middleware, $request, static function (): ResponseInterface {
            return new Response(418, ['Content-Type' => 'application/json'], '{}');
        });
        self::assertSame(500, $undocumented->getStatusCode());
        self::assertSame('Internal Server Error', $this->decode($undocumented)['detail']);
        self::assertArrayNotHasKey('errors', $this->decode($undocumented));

        $streaming = $this->dispatch($middleware, $request, static function (): ResponseInterface {
            return new Response(200, ['Content-Type' => 'text/event-stream'], "data: hi\n\n");
        });
        self::assertSame(500, $streaming->getStatusCode());

        $binary = $this->dispatch($middleware, $request, static function (): ResponseInterface {
            return new Response(200, ['Content-Type' => 'application/octet-stream'], "\x00\x01");
        });
        self::assertSame(500, $binary->getStatusCode());

        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $logMiddleware = new OpenApiValidationMiddleware(
            $this->document(),
            new OpenApiValidationOptions(mode: OpenApiValidationOptions::MODE_LOG, validateResponse: true),
            $logger,
        );
        $logged = $this->dispatch($logMiddleware, $request, static function (): ResponseInterface {
            return new Response(200, ['Content-Type' => 'application/json'], '{"id":"bad"}');
        });
        self::assertSame(200, $logged->getStatusCode());
        self::assertSame('{"id":"bad"}', (string) $logged->getBody());
        self::assertContains('OpenAPI response validation failed', $logger->messages);
    }

    #[Test]
    public function undocumentedRoutesAreRejectedByDefaultAndCanBeAllowedOrLogged(): void
    {
        $called = 0;
        $handler = static function () use (&$called): ResponseInterface {
            $called++;

            return new Response(200, ['Content-Type' => 'application/json'], '{"id":1,"name":"x"}');
        };

        $enforce = new OpenApiValidationMiddleware($this->document());
        $rejected = $this->dispatch($enforce, new ServerRequest('GET', 'http://localhost/undocumented'), $handler);
        self::assertSame(400, $rejected->getStatusCode());
        self::assertSame(0, $called);
        $payload = $this->decode($rejected);
        self::assertArrayHasKey('route', $payload['errors'] ?? []);

        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $log = new OpenApiValidationMiddleware(
            $this->document(),
            new OpenApiValidationOptions(mode: OpenApiValidationOptions::MODE_LOG),
            $logger,
        );
        $logged = $this->dispatch($log, new ServerRequest('GET', 'http://localhost/undocumented'), $handler);
        self::assertSame(200, $logged->getStatusCode());
        self::assertSame(1, $called);
        self::assertContains('OpenAPI request route is not documented', $logger->messages);

        $allowed = new OpenApiValidationMiddleware(
            $this->document(),
            new OpenApiValidationOptions(allowUndocumentedRoutes: true),
        );
        $passed = $this->dispatch($allowed, new ServerRequest('GET', 'http://localhost/undocumented'), $handler);
        self::assertSame(200, $passed->getStatusCode());
        self::assertSame(2, $called);
    }

    #[Test]
    public function responseValidationLogsSkippedNonJsonSchemaAndRejectsNonSeekableJson(): void
    {
        $document = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Response API', 'version' => '1.0.0'],
            'paths' => [
                '/text' => [
                    'get' => [
                        'operationId' => 'text',
                        'responses' => [
                            '200' => [
                                'description' => 'OK',
                                'content' => ['text/plain' => ['schema' => ['type' => 'string']]],
                            ],
                        ],
                    ],
                ],
                '/stream' => [
                    'get' => [
                        'operationId' => 'stream',
                        'responses' => [
                            '200' => [
                                'description' => 'OK',
                                'content' => ['application/json' => ['schema' => ['type' => 'object']]],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $middleware = new OpenApiValidationMiddleware(
            $document,
            new OpenApiValidationOptions(validateResponse: true),
            $logger,
        );
        $handler = static function (ServerRequestInterface $request): ResponseInterface {
            if ($request->getUri()->getPath() === '/text') {
                return new Response(200, ['Content-Type' => 'text/plain'], 'plain');
            }

            return new Response(200, ['Content-Type' => 'application/json'], new NonSeekableResponseStream('{"a":1}'));
        };

        $text = $this->dispatch($middleware, new ServerRequest('GET', 'http://localhost/text'), $handler);
        self::assertSame(200, $text->getStatusCode());
        self::assertSame('plain', (string) $text->getBody());
        self::assertContains('OpenAPI response validation skipped', $logger->messages);

        $stream = $this->dispatch($middleware, new ServerRequest('GET', 'http://localhost/stream'), $handler);
        self::assertSame(500, $stream->getStatusCode());
    }

    #[Test]
    public function responseValidationFailureHidesInternalErrorsWhileLoggingDetails(): void
    {
        $logger = new class () extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<array-key, mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [
                    'level' => $level,
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }
        };
        $middleware = new OpenApiValidationMiddleware(
            $this->document(),
            new OpenApiValidationOptions(validateResponse: true),
            $logger,
        );
        $request = new ServerRequest('GET', 'http://localhost/items/5', ['X-Token' => 'secret']);

        $response = $this->dispatch($middleware, $request, static function (): ResponseInterface {
            return new Response(200, ['Content-Type' => 'application/json'], '{"id":"bad","secret":"leak"}');
        });

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $body = (string) $response->getBody();
        $payload = $this->decode($response);
        self::assertSame(500, $payload['status']);
        self::assertSame('Internal Server Error', $payload['title']);
        self::assertSame('Internal Server Error', $payload['detail']);
        self::assertArrayNotHasKey('errors', $payload);
        self::assertArrayNotHasKey('exception', $payload);
        self::assertArrayNotHasKey('trace', $payload);
        self::assertStringNotContainsString('response.id', $body);
        self::assertStringNotContainsString('response.name', $body);
        self::assertStringNotContainsString('leak', $body);

        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertSame('OpenAPI response validation failed', $logger->records[0]['message']);
        self::assertArrayHasKey('errors', $logger->records[0]['context']);
        self::assertIsArray($logger->records[0]['context']['errors']);
        self::assertNotEmpty($logger->records[0]['context']['errors']);
    }

    #[Test]
    public function middlewareAcceptsPrebuiltValidatorAndDocumentObjects(): void
    {
        $middleware = new OpenApiValidationMiddleware(
            OpenApiRequestValidator::fromArray($this->document()),
        );
        self::assertInstanceOf(OpenApiValidationOptions::class, $middleware->options());
        self::assertInstanceOf(OpenApiRequestValidator::class, $middleware->validator());

        $fromGenerator = new OpenApiValidationMiddleware(
            (new OpenApiGenerator())
                ->route('GET', '/ping', null, [
                    'operationId' => 'ping',
                    'responses' => ['200' => ['description' => 'Pong']],
                ]),
        );
        $response = $this->dispatch(
            $fromGenerator,
            new ServerRequest('GET', 'http://localhost/ping'),
            static fn (): ResponseInterface => new Response(200, ['Content-Type' => 'text/plain'], 'pong'),
        );
        self::assertSame(200, $response->getStatusCode());
    }
}

final class NonSeekableResponseStream implements \Psr\Http\Message\StreamInterface
{
    private string $content;

    private int $position = 0;

    public function __construct(string $content)
    {
        $this->content = $content;
    }

    public function __toString(): string
    {
        return substr($this->content, $this->position);
    }

    public function close(): void
    {
    }

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->position >= strlen($this->content);
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new \RuntimeException('Stream is not seekable');
    }

    public function rewind(): void
    {
        throw new \RuntimeException('Stream is not seekable');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('Stream is not writable');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        $chunk = substr($this->content, $this->position, $length);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        $contents = substr($this->content, $this->position);
        $this->position = strlen($this->content);

        return $contents;
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
