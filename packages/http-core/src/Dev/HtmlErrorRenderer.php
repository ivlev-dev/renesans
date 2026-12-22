<?php

declare(strict_types=1);

namespace Renesans\Http\Dev;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Error\ExceptionMapper;
use Renesans\Http\Message\ReasonPhrases;
use Renesans\Http\Message\Response;
use Throwable;

/**
 * Renders an HTML error page.
 *
 * With debug enabled it exposes the exception, trace, masked request context,
 * a bounded source snippet and runtime information for local development.
 * Without debug it returns a generic page that never leaks internal details.
 */
final class HtmlErrorRenderer implements ErrorRendererInterface
{
    private const string REDACTED = '[REDACTED]';

    private const string SENSITIVE_KEY_PATTERN = '/(pass(word)?|secret|token|key|auth|cookie|session|signature|credential|pin|otp)/i';

    private const string SENSITIVE_HEADER_PATTERN = '/(authorization|proxy-authorization|cookie|set-cookie|x-api-key|api-key|apikey|x-auth-token|x-csrf-token|x-xsrf-token|token|secret)/i';

    private readonly ExceptionMapper $mapper;

    private readonly ?string $projectRoot;

    public function __construct(
        ?ExceptionMapper $mapper = null,
        ?string $projectRoot = null,
        private readonly int $contextLines = 10,
    ) {
        $this->mapper = $mapper ?? new ExceptionMapper();
        $root = $projectRoot ?? (getcwd() ?: null);
        $resolved = $root !== null ? realpath($root) : false;
        $this->projectRoot = $resolved !== false ? $resolved : null;

        if ($this->contextLines < 0 || $this->contextLines > 100) {
            throw new \InvalidArgumentException('Error source context lines must be between 0 and 100');
        }
    }

    public function render(
        Throwable $error,
        ?ServerRequestInterface $request = null,
        bool $debug = false,
    ): ResponseInterface {
        $mapped = $this->mapper->toResponse($error, false);
        $status = $mapped->getStatusCode();
        $title = ReasonPhrases::get($status);
        $title = $title !== '' ? $title : ($status >= 500 ? 'Internal Server Error' : 'HTTP Error');

        $headers = $mapped->getHeaders();
        unset($headers['Content-Type'], $headers['content-type'], $headers['Content-Length'], $headers['content-length']);
        $headers['Content-Type'] = ['text/html; charset=UTF-8'];
        $headers['Cache-Control'] = ['no-store'];
        $headers['X-Content-Type-Options'] = ['nosniff'];

        $body = $debug
            ? $this->renderDebug($error, $request, $status, $title)
            : $this->renderProduction($status, $title);

        return new Response($status, $headers, $body);
    }

    private function renderProduction(int $status, string $title): string
    {
        $escapedTitle = self::e($title);
        $escapedStatus = (string) $status;

        return '<!DOCTYPE html>'
            . '<html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $escapedStatus . ' ' . $escapedTitle . '</title>'
            . '<style>body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:#f5f5f5;color:#1f2937;display:flex;align-items:center;justify-content:center;min-height:100vh}'
            . '.box{max-width:640px;padding:2rem 2.5rem;background:#fff;border-radius:8px;box-shadow:0 1px 4px rgba(0,0,0,.12)}'
            . 'h1{margin:0 0 .5rem;font-size:2rem}p{margin:0;color:#4b5563}</style></head>'
            . '<body><div class="box"><h1>' . $escapedStatus . ' ' . $escapedTitle . '</h1>'
            . '<p>The request could not be completed. Please try again later.</p></div></body></html>';
    }

    private function renderDebug(
        Throwable $error,
        ?ServerRequestInterface $request,
        int $status,
        string $title,
    ): string {
        $exceptionClass = self::e($error::class);
        $message = self::e($error->getMessage() !== '' ? $error->getMessage() : $title);
        $location = self::e($error->getFile()) . ':' . $error->getLine();

        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $status . ' ' . self::e($title) . ' — ' . $exceptionClass . '</title>'
            . '<style>'
            . 'body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:#111827;color:#e5e7eb;line-height:1.5}'
            . '.wrap{max-width:1100px;margin:0 auto;padding:2rem 1.5rem 4rem}'
            . 'h1{margin:0 0 .5rem;font-size:1.6rem;color:#f87171}h2{margin:0 0 .75rem;font-size:1.1rem;color:#93c5fd}'
            . 'section{background:#1f2937;border:1px solid #374151;border-radius:8px;padding:1.25rem;margin:1.25rem 0}'
            . '.summary{border-color:#7f1d1d;background:#1f1717}.message{font-size:1.05rem;color:#fecaca;white-space:pre-wrap;word-break:break-word}'
            . '.location{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;color:#9ca3af}'
            . 'table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:.35rem .5rem;border-bottom:1px solid #374151;vertical-align:top}'
            . 'th{width:14rem;color:#9ca3af;font-weight:500}td,code,pre{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:.88rem;word-break:break-word}'
            . 'pre{margin:0;overflow:auto;background:#0b1220;border-radius:6px;padding:1rem}.line{display:block;padding:0 .5rem}'
            . '.line.highlight{background:#7f1d1d}.ln{display:inline-block;width:3.5rem;color:#6b7280;user-select:none}'
            . '.trace{margin:0;padding-left:1.25rem}.trace li{margin:.25rem 0}'
            . 'a{color:#93c5fd;text-decoration:none}a:hover{text-decoration:underline}.meta{color:#9ca3af}'
            . '</style></head><body><div class="wrap">';

        $html .= '<section class="summary"><h1>' . $status . ' ' . self::e($title) . '</h1>'
            . '<div class="meta">' . $exceptionClass . '</div>'
            . '<p class="message">' . $message . '</p>'
            . '<div class="location">' . $location . '</div></section>';

        $snippet = $this->renderSnippet($error->getFile(), $error->getLine());

        if ($snippet !== '') {
            $html .= '<section><h2>Code snippet</h2>' . $snippet . '</section>';
        }

        $html .= $this->renderRequestSection($request);
        $html .= $this->renderTraceSection($error);
        $html .= $this->renderRuntimeSection();

        $previous = $error->getPrevious();
        $previousItems = '';

        while ($previous !== null) {
            $previousItems .= '<li><strong>' . self::e($previous::class) . '</strong><br>'
                . self::e($previous->getMessage()) . '<br><span class="meta">'
                . self::e($previous->getFile()) . ':' . $previous->getLine() . '</span></li>';
            $previous = $previous->getPrevious();
        }

        if ($previousItems !== '') {
            $html .= '<section><h2>Previous exceptions</h2><ul class="trace">' . $previousItems . '</ul></section>';
        }

        $html .= '</div></body></html>';

        return $html;
    }

    private function renderSnippet(string $file, int $line): string
    {
        if ($this->projectRoot === null || $this->contextLines === 0) {
            return '';
        }

        $realFile = realpath($file);

        if ($realFile === false || !is_file($realFile) || !is_readable($realFile)) {
            return '';
        }

        $prefix = $this->projectRoot . DIRECTORY_SEPARATOR;

        if (!str_starts_with($realFile, $prefix)) {
            return '';
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $lines = @file($realFile, \FILE_IGNORE_NEW_LINES);
        if ($lines === false || $lines === []) {
            return '';
        }

        $first = max(1, $line - $this->contextLines);
        $last = min(count($lines), $line + $this->contextLines);
        $output = '<pre><code>';

        for ($number = $first; $number <= $last; $number++) {
            $code = $lines[$number - 1] ?? '';
            $class = $number === $line ? 'line highlight' : 'line';
            $output .= '<span class="' . $class . '"><span class="ln">' . $number . '</span>'
                . self::e($code) . '</span>';
        }

        return $output . '</code></pre>';
    }

    private function renderRequestSection(?ServerRequestInterface $request): string
    {
        if ($request === null) {
            return '<section><h2>Request</h2><p class="meta">No request context available.</p></section>';
        }

        $uri = $request->getUri();
        $path = $uri->getPath();
        $path = $path !== '' ? $path : '/';
        $route = $request->getAttribute('_route');
        $route = is_string($route) && $route !== '' ? $route : null;
        $requestId = self::firstString($request->getAttribute('request_id'), $request->getHeaderLine('X-Request-Id'));
        $traceId = self::traceId($request);

        $rows = '';
        $rows .= self::row('Method', strtoupper($request->getMethod()));
        $rows .= self::row('Path', $path);
        $rows .= self::row('Route', $route ?? '—');
        $rows .= self::row('Request ID', $requestId !== '' ? $requestId : '—');
        $rows .= self::row('Trace ID', $traceId !== '' ? $traceId : '—');

        $controller = $request->getAttribute('_controller');
        if (is_string($controller) && trim($controller) !== '') {
            $rows .= self::row('Controller', trim($controller));
        }

        $html = '<section><h2>Request</h2><table>' . $rows . '</table></section>';

        $query = self::maskArray($request->getQueryParams());
        $routeParams = $request->getAttribute('_route_params');

        if ($query !== [] || (is_array($routeParams) && $routeParams !== [])) {
            $html .= '<section><h2>Query &amp; route parameters</h2><table>';
            $html .= self::rowsForArray('query', $query);

            if (is_array($routeParams)) {
                $html .= self::rowsForArray('route', self::maskArray($routeParams));
            }

            $html .= '</table></section>';
        }

        $headerRows = '';

        foreach ($request->getHeaders() as $name => $values) {
            $headerName = (string) $name;
            $value = preg_match(self::SENSITIVE_HEADER_PATTERN, $headerName) === 1
                ? self::REDACTED
                : implode(', ', array_map(static fn (mixed $item): string => (string) $item, $values));
            $headerRows .= self::row($headerName, $value);
        }

        if ($headerRows !== '') {
            $html .= '<section><h2>Request headers</h2><table>' . $headerRows . '</table></section>';
        }

        return $html;
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private static function rowsForArray(string $prefix, array $values): string
    {
        $rows = '';

        foreach ($values as $key => $value) {
            $label = $prefix . '[' . (string) $key . ']';
            $display = self::stringify($value);
            $rows .= self::row($label, $display);
        }

        return $rows;
    }

    private function renderTraceSection(Throwable $error): string
    {
        $items = '';
        $frames = $error->getTrace();

        foreach ($frames as $index => $frame) {
            $file = $frame['file'] ?? '[internal]';
            $line = $frame['line'] ?? 0;
            $class = $frame['class'] ?? '';
            $type = $frame['type'] ?? '';
            $function = $frame['function'];
            $location = self::e($file) . ':' . $line;

            if ($file !== '[internal]') {
                $href = 'file://' . $file;
                $location = '<a href="' . self::e($href) . '">' . $location . '</a>';
            }

            $items .= '<li><span class="meta">#' . $index . '</span> ' . $location
                . ' — <code>' . self::e($class . $type . $function) . '()</code></li>';
        }

        if ($items === '') {
            $items = '<li class="meta">No stack frames.</li>';
        }

        return '<section><h2>Stack trace</h2><ul class="trace">' . $items . '</ul></section>';
    }

    private function renderRuntimeSection(): string
    {
        $rows = '';
        $rows .= self::row('PHP version', \PHP_VERSION);
        $rows .= self::row('SAPI', \PHP_SAPI);
        $rows .= self::row('OS', \PHP_OS_FAMILY);
        $rows .= self::row('Peak memory', (string) memory_get_peak_usage(true) . ' bytes');

        return '<section><h2>Runtime</h2><table>' . $rows . '</table></section>';
    }

    private static function row(string $label, string $value): string
    {
        return '<tr><th>' . self::e($label) . '</th><td>' . self::e($value) . '</td></tr>';
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private static function maskArray(array $values): array
    {
        $masked = [];

        foreach ($values as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1) {
                $masked[$key] = self::REDACTED;
                continue;
            }

            $masked[$key] = is_array($value) ? self::maskArray($value) : $value;
        }

        return $masked;
    }

    private static function stringify(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if ($value === null) {
            return 'null';
        }

        if (is_array($value)) {
            $encoded = json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);

            return $encoded !== false ? $encoded : '[array]';
        }

        if (is_object($value)) {
            if (method_exists($value, '__toString')) {
                return (string) $value;
            }

            return '[' . $value::class . ']';
        }

        return '[' . get_debug_type($value) . ']';
    }

    private static function traceId(ServerRequestInterface $request): string
    {
        $attribute = $request->getAttribute('trace_id');

        if (is_string($attribute) && $attribute !== '') {
            return $attribute;
        }

        foreach (['Renesans\\Observability\\Tracing\\Span', 'Renesans\\Observability\\Tracing\\SpanContext'] as $class) {
            $value = $request->getAttribute($class);

            if (is_object($value) && method_exists($value, 'getContext')) {
                $value = $value->getContext();
            }

            if (is_object($value)) {
                $properties = get_object_vars($value);

                if (isset($properties['traceId']) && is_string($properties['traceId']) && $properties['traceId'] !== '') {
                    return $properties['traceId'];
                }
            }
        }

        $traceparent = trim($request->getHeaderLine('traceparent'));

        if (preg_match('/^[0-9a-f]{2}-([0-9a-f]{32})-[0-9a-f]{16}-[0-9a-f]{2}$/i', $traceparent, $matches) === 1) {
            return strtolower($matches[1]);
        }

        return '';
    }

    private static function firstString(mixed ...$values): string
    {
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }
}
