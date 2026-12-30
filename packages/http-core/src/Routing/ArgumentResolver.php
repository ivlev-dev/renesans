<?php

declare(strict_types=1);

namespace Renesans\Http\Routing;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionFunctionAbstract;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use Renesans\Http\Exception\UnprocessableEntityException;
use Renesans\Http\Exception\UnsupportedMediaTypeException;
use Renesans\Http\Routing\Exception\ArgumentResolutionException;
use Throwable;

/**
 * Resolves controller arguments from the current request:
 *  - route parameters (with scalar casting) and query parameters,
 *  - ServerRequestInterface / UriInterface instances,
 *  - services from an optional ServiceResolverInterface,
 *  - DTOs mapped from the request body via an optional body mapper
 *    (duck-typed Renesans\Serializer\RequestMapper is supported), with
 *    optional payload validation.
 */
final class ArgumentResolver
{
    /** @var mixed BodyMapperInterface|callable|object with map() */
    private mixed $bodyMapper;

    /** @var mixed PayloadValidatorInterface|callable|object with validateOrThrow() */
    private mixed $validator;

    /**
     * @var \WeakMap<ReflectionFunctionAbstract, list<array{kind: string, name: string, typeName: string|null, type: \ReflectionType|null, defaultAvailable: bool, defaultValue: mixed, allowsNull: bool}>>|null
     */
    private ?\WeakMap $plans = null;

    public function __construct(
        mixed $bodyMapper = null,
        mixed $validator = null,
        private ?ServiceResolverInterface $services = null,
    ) {
        $this->bodyMapper = $bodyMapper;
        $this->validator = $validator;
    }

    public function setBodyMapper(mixed $bodyMapper): self
    {
        if (
            $bodyMapper !== null
            && !$bodyMapper instanceof BodyMapperInterface
            && !\is_callable($bodyMapper)
            && !(\is_object($bodyMapper) && \method_exists($bodyMapper, 'map'))
        ) {
            throw new InvalidArgumentException('Body mapper must implement ' . BodyMapperInterface::class . ', be callable or expose map()');
        }

        $this->bodyMapper = $bodyMapper;

        return $this;
    }

    public function getBodyMapper(): mixed
    {
        return $this->bodyMapper;
    }

    public function setValidator(mixed $validator): self
    {
        if (
            $validator !== null
            && !$validator instanceof PayloadValidatorInterface
            && !\is_callable($validator)
            && !(\is_object($validator) && \method_exists($validator, 'validateOrThrow'))
        ) {
            throw new InvalidArgumentException(
                'Validator must implement ' . PayloadValidatorInterface::class . ', be callable or expose validateOrThrow()',
            );
        }

        $this->validator = $validator;

        return $this;
    }

    public function getValidator(): mixed
    {
        return $this->validator;
    }

    public function setServiceResolver(?ServiceResolverInterface $services): self
    {
        $this->services = $services;

        return $this;
    }

    public function getServiceResolver(): ?ServiceResolverInterface
    {
        return $this->services;
    }

    /**
     * @return list<mixed>
     */
    public function resolve(ReflectionFunctionAbstract $function, ServerRequestInterface $request): array
    {
        return $this->resolveWithPlan($this->plan($function), $request);
    }

    /**
     * @return list<array{kind: string, name: string, typeName: string|null, type: \ReflectionType|null, defaultAvailable: bool, defaultValue: mixed, allowsNull: bool}>
     */
    public function plan(ReflectionFunctionAbstract $function): array
    {
        $this->plans ??= new \WeakMap();
        $plans = $this->plans;

        if (!isset($plans[$function])) {
            $plans[$function] = $this->buildPlan($function);
        }

        return $plans[$function];
    }

    /**
     * @param list<array{kind: string, name: string, typeName: string|null, type: \ReflectionType|null, defaultAvailable: bool, defaultValue: mixed, allowsNull: bool}> $plan
     * @return list<mixed>
     */
    public function resolveWithPlan(array $plan, ServerRequestInterface $request): array
    {
        if ($plan === []) {
            return [];
        }

        $arguments = [];
        $routeParams = $request->getAttribute('_route_params', []);

        if (!\is_array($routeParams)) {
            $routeParams = [];
        }

        $queryParams = null;

        foreach ($plan as $parameter) {
            $name = $parameter['name'];
            $typeName = $parameter['typeName'];

            if ($parameter['kind'] === 'class' && \is_string($typeName)) {
                if ($request instanceof $typeName) {
                    $arguments[] = $request;

                    continue;
                }

                if ($typeName === \Psr\Http\Message\UriInterface::class) {
                    $arguments[] = $request->getUri();

                    continue;
                }

                $service = $this->resolveService($typeName, $name);

                if ($service['found']) {
                    $arguments[] = $service['value'];

                    continue;
                }

                if (!\class_exists($typeName) || (new \ReflectionClass($typeName))->isAbstract() || \enum_exists($typeName)) {
                    throw ArgumentResolutionException::forParameter(
                        $name,
                        \sprintf('No service is registered for type %s', $typeName),
                    );
                }

                $arguments[] = $this->resolveBodyDto($request, $typeName, $name);

                continue;
            }

            $type = $parameter['type'];

            if (\array_key_exists($name, $routeParams)) {
                $arguments[] = $this->castValue($routeParams[$name], $type, $name);

                continue;
            }

            $queryParams ??= $request->getQueryParams();

            if (\array_key_exists($name, $queryParams)) {
                $arguments[] = $this->castValue($queryParams[$name], $type, $name);

                continue;
            }

            if ($type === null && \in_array($name, ['request', 'serverRequest', 'server_request'], true)) {
                $arguments[] = $request;

                continue;
            }

            if ($parameter['defaultAvailable']) {
                $arguments[] = $parameter['defaultValue'];

                continue;
            }

            if ($parameter['allowsNull']) {
                $arguments[] = null;

                continue;
            }

            throw ArgumentResolutionException::forParameter(
                $name,
                'No route/query value, service or default value is available',
            );
        }

        return $arguments;
    }

    /**
     * @return list<array{kind: string, name: string, typeName: string|null, type: \ReflectionType|null, defaultAvailable: bool, defaultValue: mixed, allowsNull: bool}>
     */
    private function buildPlan(ReflectionFunctionAbstract $function): array
    {
        $plan = [];

        foreach ($function->getParameters() as $parameter) {
            if ($parameter->isVariadic()) {
                break;
            }

            $name = $parameter->getName();
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $plan[] = [
                    'kind' => 'class',
                    'name' => $name,
                    'typeName' => $this->normalizeClassType($type->getName(), $parameter),
                    'type' => $type,
                    'defaultAvailable' => false,
                    'defaultValue' => null,
                    'allowsNull' => $parameter->allowsNull(),
                ];

                continue;
            }

            $defaultAvailable = $parameter->isDefaultValueAvailable();

            $plan[] = [
                'kind' => 'value',
                'name' => $name,
                'typeName' => null,
                'type' => $type,
                'defaultAvailable' => $defaultAvailable,
                'defaultValue' => $defaultAvailable ? $parameter->getDefaultValue() : null,
                'allowsNull' => $parameter->allowsNull(),
            ];
        }

        return $plan;
    }

    private function normalizeClassType(string $name, ReflectionParameter $parameter): string
    {
        if ($name === 'self' || $name === 'static') {
            $declaring = $parameter->getDeclaringClass();

            if ($declaring !== null) {
                return $declaring->getName();
            }
        }

        if ($name === 'parent') {
            $declaring = $parameter->getDeclaringClass();

            if ($declaring !== null) {
                $parent = $declaring->getParentClass();

                if ($parent !== false) {
                    return $parent->getName();
                }
            }
        }

        return $name;
    }

    /**
     * @return array{found: bool, value: mixed}
     */
    private function resolveService(string $typeName, string $parameterName): array
    {
        if ($this->services !== null && $this->services->has($typeName)) {
            $service = $this->services->get($typeName);

            if (!\is_object($service) || !$service instanceof $typeName) {
                throw ArgumentResolutionException::forParameter(
                    $parameterName,
                    \sprintf('Service %s must be an instance of %s', $typeName, $typeName),
                );
            }

            return ['found' => true, 'value' => $service];
        }

        return ['found' => false, 'value' => null];
    }

    private function resolveBodyDto(ServerRequestInterface $request, string $class, string $parameterName): object
    {
        try {
            $mapped = $this->mapBody($request, $class, $parameterName);
        } catch (Throwable $error) {
            if ($error instanceof \Renesans\Http\Exception\HttpException) {
                throw $error;
            }

            if ($this->isValidationException($error)) {
                throw $error;
            }

            $shortName = self::shortClassName($error::class);

            if ($shortName === 'UnsupportedMediaTypeException') {
                throw new UnsupportedMediaTypeException('Unsupported Media Type', [], $error);
            }

            throw ArgumentResolutionException::forParameter(
                $parameterName,
                'Invalid request body',
                $error,
            );
        }

        if (!$mapped instanceof $class) {
            throw ArgumentResolutionException::forParameter(
                $parameterName,
                \sprintf('Body mapper returned %s instead of %s', $mapped::class, $class),
            );
        }

        $this->validatePayload($mapped, $parameterName);

        return $mapped;
    }

    private function mapBody(ServerRequestInterface $request, string $class, string $parameterName): object
    {
        $mapper = $this->bodyMapper;

        if ($mapper === null) {
            throw ArgumentResolutionException::forParameter(
                $parameterName,
                \sprintf('Body mapper is not configured to map the request body to %s', $class),
            );
        }

        if ($mapper instanceof BodyMapperInterface) {
            return $mapper->map($request, $class);
        }

        if (\is_object($mapper) && \method_exists($mapper, 'map')) {
            $result = \call_user_func([$mapper, 'map'], $request, $class);

            if (!\is_object($result)) {
                throw ArgumentResolutionException::forParameter($parameterName, 'Body mapper must return an object');
            }

            return $result;
        }

        if (\is_callable($mapper)) {
            $result = $mapper($request, $class);

            if (!\is_object($result)) {
                throw ArgumentResolutionException::forParameter($parameterName, 'Body mapper must return an object');
            }

            return $result;
        }

        throw ArgumentResolutionException::forParameter($parameterName, 'Configured body mapper is not usable');
    }

    private function validatePayload(object $payload, string $parameterName): void
    {
        $validator = $this->validator;

        if ($validator === null) {
            return;
        }

        if ($validator instanceof PayloadValidatorInterface) {
            $validator->validate($payload);

            return;
        }

        if (\is_object($validator) && \method_exists($validator, 'validateOrThrow')) {
            \call_user_func([$validator, 'validateOrThrow'], $payload);

            return;
        }

        if (\is_callable($validator)) {
            $result = $validator($payload);

            if ($result === false) {
                throw new UnprocessableEntityException('Payload validation failed');
            }

            return;
        }

        throw ArgumentResolutionException::forParameter($parameterName, 'Configured validator is not usable');
    }

    private function castValue(mixed $value, ?\ReflectionType $type, string $name): mixed
    {
        if ($type === null) {
            return $value;
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $candidate) {
                if ($candidate instanceof ReflectionNamedType && $candidate->getName() === 'null' && $value === null) {
                    return null;
                }
            }

            if (\is_array($value)) {
                return $value;
            }

            return $this->castScalar($value, 'string', $name);
        }

        if (!$type instanceof ReflectionNamedType) {
            return $value;
        }

        if ($type->isBuiltin()) {
            return $this->castBuiltin($value, $type->getName(), $name);
        }

        $typeName = $type->getName();

        if ($value instanceof $typeName) {
            return $value;
        }

        throw ArgumentResolutionException::forParameter(
            $name,
            \sprintf('Value must be an instance of %s', $typeName),
        );
    }

    private function castBuiltin(mixed $value, string $typeName, string $name): mixed
    {
        if ($value === null) {
            if ($typeName === 'null' || $typeName === 'mixed') {
                return null;
            }

            throw ArgumentResolutionException::forParameter($name, \sprintf('Value must be of type %s', $typeName));
        }

        return match ($typeName) {
            'mixed' => $value,
            'string' => $this->castScalar($value, 'string', $name),
            'int' => $this->castScalar($value, 'int', $name),
            'float' => $this->castScalar($value, 'float', $name),
            'bool' => $this->castScalar($value, 'bool', $name),
            'array' => \is_array($value)
                ? $value
                : throw ArgumentResolutionException::forParameter($name, 'Value must be an array'),
            'iterable' => \is_iterable($value)
                ? $value
                : throw ArgumentResolutionException::forParameter($name, 'Value must be iterable'),
            'object' => \is_object($value)
                ? $value
                : throw ArgumentResolutionException::forParameter($name, 'Value must be an object'),
            default => throw ArgumentResolutionException::forParameter($name, \sprintf('Unsupported argument type %s', $typeName)),
        };
    }

    private function castScalar(mixed $value, string $typeName, string $name): mixed
    {
        if ($typeName === 'string') {
            if (\is_string($value)) {
                return $value;
            }

            if (\is_int($value) || \is_float($value) || \is_bool($value)) {
                return (string) $value;
            }

            if ($value instanceof \Stringable) {
                return (string) $value;
            }

            throw ArgumentResolutionException::forParameter($name, 'Value must be a string');
        }

        if ($typeName === 'int') {
            if (\is_int($value)) {
                return $value;
            }

            if (\is_string($value) && \preg_match('/^-?\d+$/D', $value) === 1) {
                $int = (int) $value;

                if ((string) $int === $value) {
                    return $int;
                }
            }

            throw ArgumentResolutionException::forParameter($name, 'Value must be an integer');
        }

        if ($typeName === 'float') {
            if (\is_int($value) || \is_float($value)) {
                $float = (float) $value;

                if (\is_finite($float)) {
                    return $float;
                }
            }

            if (\is_string($value) && \is_numeric($value)) {
                $float = (float) $value;

                if (\is_finite($float)) {
                    return $float;
                }
            }

            throw ArgumentResolutionException::forParameter($name, 'Value must be a finite number');
        }

        if ($typeName === 'bool') {
            if (\is_bool($value)) {
                return $value;
            }

            if (\is_int($value) && ($value === 0 || $value === 1)) {
                return $value === 1;
            }

            if (\is_string($value)) {
                $lower = \strtolower(\trim($value));

                if ($lower === 'true' || $lower === '1') {
                    return true;
                }

                if ($lower === 'false' || $lower === '0') {
                    return false;
                }
            }

            throw ArgumentResolutionException::forParameter($name, 'Value must be a boolean');
        }

        return $value;
    }

    private function isValidationException(Throwable $error): bool
    {
        return \method_exists($error, 'getErrors') && \method_exists($error, 'getViolations');
    }

    private static function shortClassName(string $class): string
    {
        $position = \strrpos($class, '\\');

        return $position === false ? $class : \substr($class, $position + 1);
    }
}
