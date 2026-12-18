<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Support;

use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Response;
use Renesans\OAuth2\Server\Exception\OAuth2Exception;

final class ResponseFactory
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     */
    public static function json(array $data, int $status = 200, array $headers = []): ResponseInterface
    {
        $body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers += [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ];

        return new Response($status, $headers, $body);
    }

    /**
     * @param array<string, string> $headers
     */
    public static function redirect(string $location, int $status = 302, array $headers = []): ResponseInterface
    {
        $headers += [
            'Location' => $location,
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ];

        return new Response($status, $headers);
    }

    /**
     * @param array<string, string> $headers
     */
    public static function empty(int $status = 200, array $headers = []): ResponseInterface
    {
        $headers += [
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ];

        return new Response($status, $headers);
    }

    public static function oauthError(OAuth2Exception $exception, ?string $state = null): ResponseInterface
    {
        $data = [
            'error' => $exception->getError(),
            'error_description' => $exception->getErrorDescription(),
        ];

        if ($state !== null) {
            $data['state'] = $state;
        }

        return self::json($data, $exception->getHttpStatus(), $exception->getHeaders());
    }
}
