<?php

declare(strict_types=1);

namespace Renesans\OpenApi;

use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;

final class OpenApiHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly Document|OpenApi|OpenApiGenerator $source,
        private readonly int $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $method = strtoupper($request->getMethod());

        if ($method !== 'GET' && $method !== 'HEAD') {
            return new Response(405, [
                'Content-Type' => 'application/json; charset=utf-8',
                'Allow' => 'GET, HEAD',
            ], '{"error":"Method Not Allowed"}');
        }

        try {
            $json = $this->source->toJson($this->flags);
        } catch (JsonException) {
            return new Response(500, [
                'Content-Type' => 'application/json; charset=utf-8',
            ], '{"error":"Unable to encode OpenAPI document"}');
        }

        return new Response(200, [
            'Content-Type' => 'application/json; charset=utf-8',
        ], $method === 'HEAD' ? '' : $json);
    }
}
