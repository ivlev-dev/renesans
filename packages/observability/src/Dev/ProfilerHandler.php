<?php

declare(strict_types=1);

namespace Renesans\Observability\Dev;

use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;

/**
 * PSR-15 endpoint returning a stored request profile as JSON.
 *
 * Handles /_profiler/{token}, /_profiler/{token}.json and a router-provided
 * {token} attribute. In production (debug=false or enabled=false) it always
 * responds with 404, revealing nothing about stored profiles.
 */
final class ProfilerHandler implements RequestHandlerInterface
{
    private readonly ProfilerOptions $options;

    public function __construct(
        private readonly Profiler $profiler,
        ProfilerOptions|bool|null $options = null,
    ) {
        if ($options === null) {
            $this->options = new ProfilerOptions();
        } elseif (is_bool($options)) {
            $this->options = new ProfilerOptions(debug: $options);
        } else {
            $this->options = $options;
        }
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->options->isActive()) {
            return $this->notFound();
        }

        $method = strtoupper($request->getMethod());

        if ($method !== 'GET' && $method !== 'HEAD') {
            return new Response(
                405,
                ['Content-Type' => 'application/problem+json', 'Allow' => 'GET, HEAD', 'Cache-Control' => 'no-store'],
                '{"type":"about:blank","title":"Method Not Allowed","status":405}',
            );
        }

        $token = $this->resolveToken($request);

        if ($token === null) {
            return $this->notFound();
        }

        $profile = $this->profiler->getProfile($token);

        if ($profile === null) {
            return $this->notFound();
        }

        try {
            $body = json_encode(
                $profile->toArray(),
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
                    | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
            );
        } catch (JsonException) {
            return new Response(
                500,
                ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store'],
                '{"type":"about:blank","title":"Internal Server Error","status":500}',
            );
        }

        return new Response(
            200,
            [
                'Content-Type' => 'application/json; charset=utf-8',
                'Cache-Control' => 'no-store',
                'X-Debug-Token' => $profile->token,
            ],
            $body,
        );
    }

    private function resolveToken(ServerRequestInterface $request): ?string
    {
        $attribute = $request->getAttribute('token');

        if (is_string($attribute) && $attribute !== '') {
            $attribute = preg_replace('/\.json$/', '', $attribute);

            if (is_string($attribute) && preg_match('/^[A-Za-z0-9_-]{1,128}$/', $attribute) === 1) {
                return $attribute;
            }
        }

        $path = $request->getUri()->getPath();
        $matches = [];

        if (preg_match('#^/_profiler/([A-Za-z0-9_-]{1,128})(?:\.json|/json)?$#', $path, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    private function notFound(): ResponseInterface
    {
        return new Response(
            404,
            ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store'],
            '{"type":"about:blank","title":"Not Found","status":404}',
        );
    }
}
