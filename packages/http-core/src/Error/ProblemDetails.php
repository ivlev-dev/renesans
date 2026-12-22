<?php

declare(strict_types=1);

namespace Renesans\Http\Error;

use JsonException;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\ReasonPhrases;
use Renesans\Http\Message\Response;
use Throwable;

/**
 * Builds RFC 9457 Problem Details responses (application/problem+json).
 */
final class ProblemDetails
{
    private const string CONTENT_TYPE = 'application/problem+json';

    /**
     * @param array<string, list<string>> $errors
     * @param array<string, string|list<string>> $headers
     */
    public static function create(
        int $status,
        ?string $detail = null,
        array $errors = [],
        array $headers = [],
        ?Throwable $error = null,
        bool $debug = false,
    ): ResponseInterface {
        $title = ReasonPhrases::get($status);

        if ($title === '') {
            $title = $status >= 500 ? 'Internal Server Error' : 'HTTP Error';
        }

        $payload = [
            'type' => 'about:blank',
            'title' => $title,
            'status' => $status,
            'detail' => $detail ?? $title,
        ];

        if ($errors !== []) {
            $payload['errors'] = $errors;
        }

        if ($debug && $error !== null) {
            $payload['exception'] = $error::class;
            $payload['trace'] = self::formatTrace($error);
        }

        try {
            $body = \json_encode(
                $payload,
                \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException) {
            $body = \json_encode([
                'type' => 'about:blank',
                'title' => $title,
                'status' => $status,
                'detail' => $detail ?? $title,
            ], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

            if (!\is_string($body)) {
                $body = '{"type":"about:blank","title":"Internal Server Error","status":500,"detail":"Internal Server Error"}';
            }
        }

        $responseHeaders = $headers;
        $responseHeaders['Content-Type'] = self::CONTENT_TYPE;

        return new Response($status, $responseHeaders, $body);
    }

    /**
     * @return list<string>
     */
    private static function formatTrace(Throwable $error): array
    {
        $trace = [];

        foreach ($error->getTrace() as $frame) {
            $file = $frame['file'] ?? '[internal]';
            $line = $frame['line'] ?? 0;
            $class = isset($frame['class']) ? $frame['class'] . '::' : '';
            $trace[] = $file . ':' . $line . ' ' . $class . $frame['function'] . '()';
        }

        return $trace;
    }
}
