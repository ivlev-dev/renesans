<?php

declare(strict_types=1);

namespace Renesans\OpenApi;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Renesans\Http\Error\ProblemDetails;
use Renesans\OpenApi\Validation\RequestValidationResult;
use Renesans\OpenApi\Validation\ResponseValidationResult;
use Renesans\OpenApi\Validation\ValidationError;

/**
 * PSR-15 middleware performing runtime request validation against an OpenAPI
 * 3.1 document, with optional response validation.
 */
final class OpenApiValidationMiddleware implements MiddlewareInterface
{
    private readonly OpenApiRequestValidator $validator;

    private readonly OpenApiValidationOptions $options;

    private readonly ?LoggerInterface $logger;

    /**
     * @param OpenApiRequestValidator|Document|OpenApi|OpenApiGenerator|array<string, mixed>|string $document
     * @param OpenApiValidationOptions|array<array-key, mixed>|null $options
     */
    public function __construct(
        OpenApiRequestValidator|Document|OpenApi|OpenApiGenerator|array|string $document,
        OpenApiValidationOptions|array|null $options = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->options = match (true) {
            $options instanceof OpenApiValidationOptions => $options,
            is_array($options) => OpenApiValidationOptions::fromArray($options),
            default => new OpenApiValidationOptions(),
        };

        $this->validator = $document instanceof OpenApiRequestValidator
            ? $document
            : new OpenApiRequestValidator($document, $this->options->compiledCacheDirectory);
        $this->logger = $logger;
    }

    public function validator(): OpenApiRequestValidator
    {
        return $this->validator;
    }

    public function options(): OpenApiValidationOptions
    {
        return $this->options;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        $path = $request->getUri()->getPath();

        if ($path === '') {
            $path = '/';
        }

        if ($this->isIgnored($method, $path)) {
            return $handler->handle($request);
        }

        $result = $this->validator->validate($request);

        if (!$result->matched) {
            if ($this->options->allowUndocumentedRoutes) {
                return $handler->handle($request);
            }

            $this->logger?->warning('OpenAPI request route is not documented', [
                'method' => $method,
                'path' => $path,
            ]);

            if ($this->options->mode !== OpenApiValidationOptions::MODE_LOG) {
                $unmatched = new RequestValidationResult(
                    false,
                    null,
                    null,
                    $method,
                    [
                        new ValidationError(
                            ValidationError::LOCATION_ROUTE,
                            '/route',
                            'route',
                            'Route "' . $method . ' ' . $path . '" is not documented',
                        ),
                    ],
                    $request,
                );

                return $this->requestFailureResponse($unmatched, $request);
            }
        }

        if (!$result->isValid()) {
            $this->logger?->warning('OpenAPI request validation failed', [
                'method' => $method,
                'path' => $path,
                'errors' => array_map(
                    static fn (ValidationError $error): array => $error->toArray(),
                    $result->errors,
                ),
            ]);

            if ($this->options->mode !== OpenApiValidationOptions::MODE_LOG) {
                return $this->requestFailureResponse($result, $request);
            }
        }

        $response = $handler->handle($result->request);

        if ($this->options->validateResponse) {
            $responseResult = $this->validator->validateResponse($result->request, $response);

            if ($responseResult->warnings !== []) {
                $this->logger?->warning('OpenAPI response validation skipped', [
                    'method' => $method,
                    'path' => $path,
                    'status' => $response->getStatusCode(),
                    'warnings' => $responseResult->warnings,
                ]);
            }

            if (!$responseResult->isValid()) {
                $this->logger?->warning('OpenAPI response validation failed', [
                    'method' => $method,
                    'path' => $path,
                    'status' => $response->getStatusCode(),
                    'errors' => array_map(
                        static fn (ValidationError $error): array => $error->toArray(),
                        $responseResult->errors,
                    ),
                ]);

                if ($this->options->mode !== OpenApiValidationOptions::MODE_LOG) {
                    return $this->responseFailureResponse($responseResult);
                }
            }
        }

        return $response;
    }

    private function requestFailureResponse(
        RequestValidationResult $result,
        ServerRequestInterface $request,
    ): ResponseInterface {
        $handler = $this->options->failureHandler;

        if ($handler !== null) {
            return $handler($result, $request);
        }

        return ProblemDetails::create(
            $this->options->statusCode,
            'Request validation failed',
            $result->errorsByField(),
        );
    }

    private function responseFailureResponse(ResponseValidationResult $result): ResponseInterface
    {
        return ProblemDetails::create(500);
    }

    private function isIgnored(string $method, string $path): bool
    {
        if (in_array($method, $this->options->ignoreMethods, true)) {
            return true;
        }

        foreach ($this->options->ignorePaths as $pattern) {
            if ($pattern === $path) {
                return true;
            }

            if (str_contains($pattern, '*')) {
                $regex = '~^' . str_replace('\\*', '.*', preg_quote($pattern, '~')) . '$~';

                if (preg_match($regex, $path) === 1) {
                    return true;
                }
            }
        }

        return false;
    }
}
