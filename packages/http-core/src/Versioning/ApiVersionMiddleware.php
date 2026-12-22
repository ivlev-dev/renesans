<?php

declare(strict_types=1);

namespace Renesans\Http\Versioning;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Error\ProblemDetails;

/**
 * Resolves the requested API version, rejects invalid/unsupported versions
 * with Problem Details, stores the version in a request attribute, adds the
 * X-API-Version response header and emits deprecation headers for deprecated
 * versions.
 */
final class ApiVersionMiddleware implements MiddlewareInterface
{
    private readonly ApiVersionMiddlewareOptions $options;

    private readonly ?ApiVersionResolverInterface $resolver;

    /** @var (callable(ServerRequestInterface): mixed)|null */
    private mixed $callableResolver = null;

    /**
     * @param ApiVersionMiddlewareOptions|array<array-key, mixed>|null $options
     * @param (callable(ServerRequestInterface): (ApiVersion|string|null|ApiVersionResolution))|null $resolver
     */
    public function __construct(
        ApiVersionMiddlewareOptions|array|null $options = null,
        ApiVersionResolverInterface|callable|null $resolver = null,
    ) {
        $this->options = match (true) {
            $options instanceof ApiVersionMiddlewareOptions => $options,
            is_array($options) => ApiVersionMiddlewareOptions::fromArray($options),
            default => new ApiVersionMiddlewareOptions(),
        };

        if ($resolver instanceof ApiVersionResolverInterface) {
            $this->resolver = $resolver;
        } elseif ($resolver !== null) {
            $this->resolver = null;
            $this->callableResolver = $resolver;
        } else {
            $this->resolver = new ApiVersionResolver();
        }
    }

    public function options(): ApiVersionMiddlewareOptions
    {
        return $this->options;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->options->enabled) {
            return $handler->handle($request);
        }

        $resolution = $this->resolve($request);

        if ($resolution->error !== null) {
            return ProblemDetails::create(
                $this->options->invalidFormatStatus,
                'Invalid API version: ' . $resolution->error,
            );
        }

        $version = $resolution->version;
        $source = $resolution->source;

        if ($version === null) {
            if ($this->options->defaultVersion === null) {
                return $handler->handle($request);
            }

            $version = $this->options->defaultVersion;
            $source = ApiVersionSource::Default;
        }

        if (!$this->options->isSupported($version)) {
            return $this->unsupportedResponse($version);
        }

        $sourceValue = $source?->value;

        if ($sourceValue === null) {
            $sourceValue = ApiVersionSource::Resolver->value;
        }

        $attributeName = $this->options->attributeName;
        $request = $request
            ->withAttribute($attributeName, $version)
            ->withAttribute($attributeName . '_string', (string) $version)
            ->withAttribute($attributeName . '_source', $sourceValue);

        $response = $handler->handle($request);

        if ($this->options->addHeaderToResponses) {
            $response = $response->withHeader($this->options->responseHeaderName, (string) $version);
        }

        $deprecation = $this->options->deprecationFor($version);

        if ($deprecation !== null) {
            $response = DeprecationHeaders::apply($response, $deprecation, 'API version ' . $version);
        }

        return $response;
    }

    private function unsupportedResponse(ApiVersion $version): ResponseInterface
    {
        $supported = $this->options->supportedVersionStrings();
        $detail = 'Unsupported API version "' . $version . '"';

        if ($supported !== []) {
            $detail .= '; supported versions: ' . implode(', ', $supported);
        }

        return ProblemDetails::create($this->options->unsupportedStatus, $detail);
    }

    private function resolve(ServerRequestInterface $request): ApiVersionResolution
    {
        if ($this->resolver !== null) {
            return $this->resolver->resolve($request);
        }

        if ($this->callableResolver !== null) {
            return $this->normalizeCallableResult(($this->callableResolver)($request));
        }

        return ApiVersionResolution::none();
    }

    private function normalizeCallableResult(mixed $result): ApiVersionResolution
    {
        if ($result instanceof ApiVersionResolution) {
            return $result;
        }

        if ($result === null) {
            return ApiVersionResolution::none();
        }

        if ($result instanceof ApiVersion) {
            return ApiVersionResolution::found($result, ApiVersionSource::Resolver, (string) $result);
        }

        if (is_string($result)) {
            if (trim($result) === '') {
                return ApiVersionResolution::none();
            }

            try {
                return ApiVersionResolution::found(
                    ApiVersion::parse($result),
                    ApiVersionSource::Resolver,
                    $result,
                );
            } catch (InvalidArgumentException $exception) {
                return ApiVersionResolution::invalid(ApiVersionSource::Resolver, $result, $exception->getMessage());
            }
        }

        return ApiVersionResolution::invalid(
            ApiVersionSource::Resolver,
            '',
            'Custom API version resolver returned an unsupported value',
        );
    }
}
