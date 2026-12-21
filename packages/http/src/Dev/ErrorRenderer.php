<?php

declare(strict_types=1);

namespace Renesans\Http\Dev;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Negotiates between a human-readable HTML error page (browsers) and
 * Problem Details JSON (API clients) based on the Accept header.
 */
final class ErrorRenderer implements ErrorRendererInterface
{
    public function __construct(
        private readonly HtmlErrorRenderer $html = new HtmlErrorRenderer(),
        private readonly JsonErrorRenderer $json = new JsonErrorRenderer(),
        private readonly bool $preferHtml = false,
    ) {
    }

    public function render(
        Throwable $error,
        ?ServerRequestInterface $request = null,
        bool $debug = false,
    ): ResponseInterface {
        if ($this->prefersHtml($request)) {
            return $this->html->render($error, $request, $debug);
        }

        return $this->json->render($error, $request, $debug);
    }

    private function prefersHtml(?ServerRequestInterface $request): bool
    {
        if ($request === null) {
            return $this->preferHtml;
        }

        $accept = trim($request->getHeaderLine('Accept'));

        if ($accept === '') {
            return $this->preferHtml;
        }

        $htmlQuality = 0.0;
        $jsonQuality = 0.0;

        foreach (explode(',', $accept) as $item) {
            $parts = explode(';', $item);
            $mediaType = strtolower(trim($parts[0]));
            array_shift($parts);

            if ($mediaType === '') {
                continue;
            }

            $quality = 1.0;

            foreach ($parts as $parameter) {
                $pair = explode('=', $parameter, 2);

                if (count($pair) !== 2 || strtolower(trim($pair[0])) !== 'q') {
                    continue;
                }

                $value = trim($pair[1]);

                if (is_numeric($value)) {
                    $quality = max(0.0, min(1.0, (float) $value));
                }
            }

            if ($quality <= 0.0) {
                continue;
            }

            if ($mediaType === 'text/html' || $mediaType === 'application/xhtml+xml' || $mediaType === 'text/*') {
                $htmlQuality = max($htmlQuality, $quality);
                continue;
            }

            if (
                $mediaType === 'application/problem+json'
                || $mediaType === 'application/json'
                || str_ends_with($mediaType, '+json')
            ) {
                $jsonQuality = max($jsonQuality, $quality);
            }
        }

        if ($htmlQuality > 0.0 || $jsonQuality > 0.0) {
            return $htmlQuality >= $jsonQuality && $htmlQuality > 0.0;
        }

        return $this->preferHtml;
    }
}
