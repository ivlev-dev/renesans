<?php

declare(strict_types=1);

namespace Renesans\OpenApi;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;

final class SwaggerUiHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly string $specUrl = '/openapi.json',
        private readonly string $title = 'API Documentation',
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $method = strtoupper($request->getMethod());

        if ($method !== 'GET' && $method !== 'HEAD') {
            return new Response(405, [
                'Content-Type' => 'text/html; charset=utf-8',
                'Allow' => 'GET, HEAD',
            ], 'Method Not Allowed');
        }

        $html = $this->render();
        $response = new Response(200, [
            'Content-Type' => 'text/html; charset=utf-8',
        ], $method === 'HEAD' ? '' : $html);

        return $response;
    }

    public function render(): string
    {
        $title = htmlspecialchars($this->title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $specUrlJson = json_encode(
            $this->specUrl,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES,
        );

        if (!is_string($specUrlJson)) {
            $specUrlJson = '""';
        }

        return '<!DOCTYPE html>'
            . '<html lang="en">'
            . '<head>'
            . '<meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $title . '</title>'
            . '<link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@5/swagger-ui.css">'
            . '</head>'
            . '<body>'
            . '<div id="swagger-ui"></div>'
            . '<script src="https://unpkg.com/swagger-ui-dist@5/swagger-ui-bundle.js"></script>'
            . '<script>'
            . 'window.addEventListener("load", function () {'
            . 'window.ui = SwaggerUIBundle({url: ' . $specUrlJson . ', dom_id: "#swagger-ui"});'
            . '});'
            . '</script>'
            . '</body>'
            . '</html>';
    }
}
