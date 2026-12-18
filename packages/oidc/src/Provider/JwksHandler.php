<?php

declare(strict_types=1);

namespace Renesans\Oidc\Provider;

use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;

final class JwksHandler implements RequestHandlerInterface
{
    private ?string $cachedSignature = null;

    private ?string $cachedBody = null;

    private ?string $cachedEtag = null;

    public function __construct(
        private readonly OidcProviderOptions $options,
    ) {
    }

    /**
     * @return array{keys: list<array<string, mixed>>}
     */
    public function jwks(): array
    {
        return JwkExporter::exportKeys($this->options->jwksKeySet(), $this->options->signingAlgorithm);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $method = strtoupper($request->getMethod());

        if ($method !== 'GET' && $method !== 'HEAD') {
            return $this->error('method_not_allowed', 'JWKS endpoint requires HTTP GET', 405, ['Allow' => 'GET, HEAD']);
        }

        $keySet = $this->options->jwksKeySet();
        $signature = '';

        foreach ($keySet->keys() as $index => $key) {
            $signature .= $index . ':' . spl_object_id($key) . ';';
        }

        if ($this->cachedSignature !== $signature || $this->cachedBody === null || $this->cachedEtag === null) {
            try {
                $body = json_encode(
                    $this->jwks(),
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                );
            } catch (JsonException) {
                return $this->error('server_error', 'Unable to encode JWKS', 500);
            }

            $this->cachedSignature = $signature;
            $this->cachedBody = $body;
            $this->cachedEtag = '"' . hash('sha256', $body) . '"';
        }

        $body = $this->cachedBody;
        $etag = $this->cachedEtag;
        $headers = [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
            'ETag' => $etag,
        ];

        if (trim($request->getHeaderLine('If-None-Match')) === $etag) {
            return new Response(304, $headers);
        }

        return new Response(200, $headers, $method === 'HEAD' ? null : $body);
    }

    /**
     * @param array<string, string> $headers
     */
    private function error(string $error, string $description, int $status, array $headers = []): ResponseInterface
    {
        $headers += [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ];

        return new Response($status, $headers, json_encode([
            'error' => $error,
            'error_description' => $description,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
