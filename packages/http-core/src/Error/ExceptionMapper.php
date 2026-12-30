<?php

declare(strict_types=1);

namespace Renesans\Http\Error;

use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\HttpExceptionInterface;
use Renesans\Http\Message\ReasonPhrases;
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
        if ($error instanceof HttpExceptionInterface) {
            return [
                $error->getStatusCode(),
                $error->getMessage(),
                [],
                $error->getHeaders(),
            ];
        }

        if ($this->isValidationException($error)) {
            $validation = $this->validationErrors($error) ?? [];

            return [
                422,
                $error->getMessage() !== '' ? $error->getMessage() : 'Validation failed',
                $validation,
                [],
            ];
        }

        $genericStatus = $this->statusFromFrameworkException($error);

        if ($genericStatus !== null) {
            $headers = $this->headersFromError($error);

            if ($genericStatus === 405 && !isset($headers['Allow'])) {
                $allowed = $this->allowedMethodsFromError($error);

                if ($allowed !== []) {
                    $headers['Allow'] = \implode(', ', $allowed);
                }
            }

            return [
                $genericStatus,
                $debug && $error->getMessage() !== '' ? $error->getMessage() : ReasonPhrases::get($genericStatus),
                [],
                $headers,
            ];
        }

        if (\method_exists($error, 'getStatusCode')) {
            $status = \call_user_func([$error, 'getStatusCode']);

            if (\is_int($status) && $status >= 400 && $status <= 599) {
                $title = ReasonPhrases::get($status);

                return [
                    $status,
                    $debug && $error->getMessage() !== '' ? $error->getMessage() : ($title !== '' ? $title : 'HTTP Error'),
                    [],
                    [],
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

    private function isValidationException(Throwable $error): bool
    {
        return \is_a($error, 'Renesans\\Validation\\ValidationException');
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

    private function statusFromFrameworkException(Throwable $error): ?int
    {
        if (\is_a($error, 'Renesans\\Serializer\\Exception\\UnsupportedMediaTypeException')) {
            return 415;
        }

        if (\is_a($error, 'Renesans\\Serializer\\Exception\\MalformedPayloadException')) {
            return 400;
        }

        if (\is_a($error, 'Renesans\\Serializer\\Exception\\MappingException')) {
            return 400;
        }

        if (\is_a($error, 'Renesans\\Auth\\AuthenticationException')) {
            return 401;
        }

        if (\is_a($error, 'Renesans\\Auth\\Contracts\\AuthorizationException')) {
            return 403;
        }

        if (\is_a($error, 'Renesans\\Orm\\Exception\\EntityNotFoundException')) {
            return 404;
        }

        return null;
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
            if (!\is_string($name) || \preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/D', $name) !== 1) {
                continue;
            }

            if (\is_string($value)) {
                if (\strcspn($value, "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F") === \strlen($value)) {
                    $result[$name] = $value;
                }

                continue;
            }

            if (\is_array($value)) {
                $list = [];

                foreach ($value as $item) {
                    if (\is_string($item) && \strcspn($item, "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F") === \strlen($item)) {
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

}
