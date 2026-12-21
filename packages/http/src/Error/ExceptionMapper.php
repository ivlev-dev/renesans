<?php

declare(strict_types=1);

namespace Renesans\Http\Error;

use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Exception\HttpException as PublicHttpException;
use Renesans\Http\Internal\HttpException as InternalHttpException;
use Throwable;

/**
 * Maps framework, validation, authentication, authorization and routing
 * exceptions to HTTP status codes and Problem Details responses.
 */
final class ExceptionMapper
{
    public function toResponse(Throwable $error, bool $debug = false): ResponseInterface
    {
        [$status, $detail, $errors, $headers] = $this->map($error, $debug);

        return ProblemDetails::create($status, $detail, $errors, $headers, $error, $debug);
    }

    public function statusFor(Throwable $error): int
    {
        return $this->map($error, false)[0];
    }

    /**
     * @return array{int, string, array<string, list<string>>, array<string, string|list<string>>}
     */
    private function map(Throwable $error, bool $debug): array
    {
        if ($error instanceof PublicHttpException) {
            return [
                $error->getStatusCode(),
                $error->getMessage(),
                [],
                $error->getHeaders(),
            ];
        }

        if ($error instanceof InternalHttpException) {
            return [
                $error->getStatusCode(),
                $error->getMessage(),
                [],
                $error->getHeaders(),
            ];
        }

        $validation = $this->validationErrors($error);

        if ($validation !== null) {
            return [
                422,
                $error->getMessage() !== '' ? $error->getMessage() : 'Validation failed',
                $validation,
                [],
            ];
        }

        $shortName = self::shortClassName($error::class);
        $genericStatus = $this->statusFromExceptionName($shortName);

        if ($genericStatus !== null) {
            $headers = $this->headersFromError($error);
            $detail = $error->getMessage();

            if ($genericStatus === 405 && !isset($headers['Allow'])) {
                $allowed = $this->allowedMethodsFromError($error);

                if ($allowed !== []) {
                    $headers['Allow'] = \implode(', ', $allowed);
                }
            }

            return [
                $genericStatus,
                $detail !== '' ? $detail : '',
                [],
                $headers,
            ];
        }

        // Any foreign exception exposing getStatusCode()/getHeaders() is treated as an HTTP error.
        if (\method_exists($error, 'getStatusCode')) {
            $status = \call_user_func([$error, 'getStatusCode']);

            if (\is_int($status) && $status >= 400 && $status <= 599) {
                return [
                    $status,
                    $error->getMessage(),
                    [],
                    $this->headersFromError($error),
                ];
            }
        }

        return [
            500,
            $debug && $error->getMessage() !== '' ? $error->getMessage() : 'Internal Server Error',
            [],
            [],
        ];
    }

    /**
     * @return array<string, list<string>>|null
     */
    private function validationErrors(Throwable $error): ?array
    {
        if (!\method_exists($error, 'getErrors') || !\method_exists($error, 'getViolations')) {
            return null;
        }

        $raw = \call_user_func([$error, 'getErrors']);

        if (!\is_array($raw)) {
            return [];
        }

        $errors = [];

        foreach ($raw as $field => $messages) {
            $key = (string) $field;
            $errors[$key] = [];

            if (\is_array($messages)) {
                foreach ($messages as $message) {
                    $errors[$key][] = (string) $message;
                }
            } else {
                $errors[$key][] = (string) $messages;
            }
        }

        return $errors;
    }

    private function statusFromExceptionName(string $shortName): ?int
    {
        return match ($shortName) {
            'UnsupportedMediaTypeException' => 415,
            'MalformedPayloadException', 'MappingException' => 400,
            'AuthenticationException' => 401,
            'AuthorizationException', 'ForbiddenException', 'AccessDeniedException' => 403,
            'NotFoundException', 'RouteNotFoundException', 'ModelNotFoundException', 'EntityNotFoundException' => 404,
            'MethodNotAllowedException' => 405,
            'UnprocessableEntityException' => 422,
            default => null,
        };
    }

    /**
     * @return array<string, string|list<string>>
     */
    private function headersFromError(Throwable $error): array
    {
        if (!\method_exists($error, 'getHeaders')) {
            return [];
        }

        $headers = \call_user_func([$error, 'getHeaders']);

        if (!\is_array($headers)) {
            return [];
        }

        $result = [];

        foreach ($headers as $name => $value) {
            if (!\is_string($name)) {
                continue;
            }

            if (\is_string($value)) {
                $result[$name] = $value;
                continue;
            }

            if (\is_array($value)) {
                $list = [];

                foreach ($value as $item) {
                    if (\is_string($item)) {
                        $list[] = $item;
                    }
                }

                $result[$name] = $list;
            }
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function allowedMethodsFromError(Throwable $error): array
    {
        if (\method_exists($error, 'getAllowedMethods')) {
            $methods = \call_user_func([$error, 'getAllowedMethods']);

            if (\is_array($methods)) {
                $result = $this->normalizeMethods($methods);

                if ($result !== []) {
                    return $result;
                }
            }
        }

        if (\method_exists($error, 'getAllowed')) {
            $methods = \call_user_func([$error, 'getAllowed']);

            if (\is_array($methods)) {
                $result = $this->normalizeMethods($methods);

                if ($result !== []) {
                    return $result;
                }
            }
        }

        return [];
    }

    /**
     * @param array<array-key, mixed> $methods
     * @return list<string>
     */
    private function normalizeMethods(array $methods): array
    {
        $result = [];

        foreach ($methods as $methodName) {
            if (\is_string($methodName) && $methodName !== '') {
                $result[] = \strtoupper(\trim($methodName));
            }
        }

        return $result;
    }

    private static function shortClassName(string $class): string
    {
        $position = \strrpos($class, '\\');

        return $position === false ? $class : \substr($class, $position + 1);
    }
}
