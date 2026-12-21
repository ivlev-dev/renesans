<?php

declare(strict_types=1);

namespace Renesans\Observability\Dev;

use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Stream;
use Throwable;

/**
 * Renders the compact debug toolbar and safely injects it into HTML responses.
 */
final class DebugToolbarRenderer
{
    public function __construct(
        private readonly ?string $cspNonce = null,
        private readonly int $maxBodyBytes = 2_000_000,
    ) {
        if ($this->maxBodyBytes < 0) {
            throw new \InvalidArgumentException('Toolbar maxBodyBytes must not be negative');
        }
    }

    public function render(RequestProfile $profile): string
    {
        $nonce = $this->cspNonce;
        $nonceAttribute = $nonce !== null ? ' nonce="' . self::e($nonce) . '"' : '';
        $token = self::e($profile->token);
        $href = self::e('/_profiler/' . rawurlencode($profile->token));
        $status = $profile->status;
        $method = self::e($profile->method);
        $path = self::e($profile->path);
        $duration = number_format($profile->durationMs, 2, '.', '');
        $memory = number_format($profile->memoryPeakBytes / 1_048_576, 2, '.', '');
        $sqlCount = $profile->sqlCount();
        $sqlDuration = number_format($profile->sqlDurationMs, 2, '.', '');
        $httpCount = $profile->httpCount();
        $queueCount = $profile->queueCount();

        $data = json_encode(
            $profile->toArray(),
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );
        $data = $data === false ? '{}' : $data;

        return '<style' . $nonceAttribute . '>'
            . '#renesans-debug-toolbar{position:fixed;right:12px;bottom:12px;z-index:2147483647;'
            . 'font:12px/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;color:#e5e7eb;'
            . 'background:#111827;border:1px solid #374151;border-radius:8px;padding:.5rem .75rem;'
            . 'box-shadow:0 4px 16px rgba(0,0,0,.35);max-width:min(92vw,760px);display:flex;'
            . 'flex-wrap:wrap;gap:.35rem .75rem;align-items:center}'
            . '#renesans-debug-toolbar .rns-dt-title{font-weight:700;color:#93c5fd}'
            . '#renesans-debug-toolbar .rns-dt-status-err{color:#fca5a5}'
            . '#renesans-debug-toolbar a{color:#93c5fd;text-decoration:underline}'
            . '</style>'
            . '<div id="renesans-debug-toolbar" data-token="' . $token . '">'
            . '<span class="rns-dt-title">Debug</span>'
            . '<span class="' . ($status >= 500 ? 'rns-dt-status-err' : '') . '">' . $status . '</span>'
            . '<span>' . $method . ' ' . $path . '</span>'
            . '<span>' . $duration . ' ms</span>'
            . '<span>' . $memory . ' MB</span>'
            . '<span>SQL: ' . $sqlCount . ' (' . $sqlDuration . ' ms)</span>'
            . '<span>HTTP: ' . $httpCount . '</span>'
            . '<span>Queue: ' . $queueCount . '</span>'
            . '<a href="' . $href . '" target="_blank" rel="noopener">JSON</a>'
            . '<script type="application/json" id="renesans-debug-toolbar-data"' . $nonceAttribute . '>'
            . $data . '</script>'
            . '</div>';
    }

    public function inject(ResponseInterface $response, RequestProfile $profile): ResponseInterface
    {
        if ($response->hasHeader('Content-Encoding') || $response->hasHeader('Transfer-Encoding')) {
            return $response;
        }

        $body = $response->getBody();
        $size = $body->getSize();

        if ($size === null || $size > $this->maxBodyBytes || !$body->isSeekable()) {
            return $response;
        }

        try {
            $body->rewind();
            $contents = $body->getContents();
        } catch (Throwable) {
            return $response;
        }

        $toolbar = $this->render($profile);
        $position = strripos($contents, '</body>');
        $updatedContents = $position === false
            ? $contents . $toolbar
            : substr($contents, 0, $position) . $toolbar . substr($contents, $position);

        $updated = $response
            ->withBody(new Stream($updatedContents))
            ->withoutHeader('ETag')
            ->withoutHeader('Content-MD5');

        if ($response->hasHeader('Content-Length')) {
            $updated = $updated->withHeader('Content-Length', (string) strlen($updatedContents));
        }

        return $updated;
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
