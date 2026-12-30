<?php

declare(strict_types=1);

namespace Renesans\Csrf;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;
use Renesans\Session\Session;
use Renesans\Session\SessionMiddleware;
use Throwable;

final class CsrfMiddleware implements MiddlewareInterface
{
    public const string REASON_MISSING_SESSION = 'missing_session';

    public const string REASON_MISSING_TOKEN = 'missing_token';

    public const string REASON_INVALID_TOKEN = 'invalid_token';

    public const string REASON_AMBIGUOUS_TOKEN = 'ambiguous_token';

    private const string SAFE_ATTRIBUTE_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-.:';

    /**
     * @var array<string, true>
     */
    private readonly array $protectedMethods;

    /**
     * @var array<string, true>
     */
    private readonly array $exceptExact;

    /**
     * @var list<string>
     */
    private readonly array $exceptGlobs;

    private readonly bool $exceptWildcard;

    /**
     * @param (\Closure(ServerRequestInterface, ?string, string): mixed)|null $failureHandler
     */
    public function __construct(
        private readonly CsrfOptions $options = new CsrfOptions(),
        private readonly ?\Closure $failureHandler = null,
    ) {
        $protected = [];

        foreach ($this->options->protectedMethods as $method) {
            $protected[$method] = true;
        }

        $this->protectedMethods = $protected;

        $exact = [];
        $globs = [];
        $wildcard = false;

        foreach ($this->options->exceptPaths as $pattern) {
            if ($pattern === '*') {
                $wildcard = true;
                continue;
            }

            if (!str_contains($pattern, '*')) {
                $exact[self::normalizePath($pattern)] = true;
                continue;
            }

            $globs[] = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . '$#D';
        }

        $this->exceptExact = $exact;
        $this->exceptGlobs = $globs;
        $this->exceptWildcard = $wildcard;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $session = $request->getAttribute(Session::class);
        $session = $session instanceof Session ? $session : null;

        if (!$this->isProtected($request)) {
            return $handler->handle($this->withTokenAttribute($request, $session));
        }

        if ($this->shouldSkip($request)) {
            return $handler->handle($this->withTokenAttribute($request, $session));
        }

        if ($session === null) {
            return $this->fail($request, null, self::REASON_MISSING_SESSION);
        }

        $reason = '';
        $provided = $this->extractToken($request, $reason);

        if ($provided === null) {
            return $this->fail($request, null, $reason);
        }

        if (!$session->validateCsrfToken($provided)) {
            return $this->fail($request, $provided, self::REASON_INVALID_TOKEN);
        }

        return $handler->handle(
            $request->withAttribute(CsrfToken::class, new CsrfToken($provided)),
        );
    }

    public function getOptions(): CsrfOptions
    {
        return $this->options;
    }

    public static function tokenFromRequest(ServerRequestInterface $request): ?string
    {
        $token = $request->getAttribute(CsrfToken::class);

        if ($token instanceof CsrfToken) {
            return $token->value;
        }

        return is_string($token) && $token !== '' ? $token : null;
    }

    public static function tokenFor(Session|ServerRequestInterface $source): string
    {
        if ($source instanceof Session) {
            return $source->csrfToken();
        }

        $token = self::tokenFromRequest($source);

        if ($token !== null) {
            return $token;
        }

        $session = SessionMiddleware::sessionFromRequest($source);

        if ($session === null) {
            throw new MissingSessionException('Session is not available in the request');
        }

        return $session->csrfToken();
    }

    public static function hiddenInput(Session|ServerRequestInterface $source, ?string $name = null): string
    {
        $field = $name ?? '_token';

        if ($field === '' || str_contains($field, "\0")) {
            throw new InvalidArgumentException('Invalid CSRF field name');
        }

        $token = self::tokenFor($source);
        $escapedName = self::escapeAttribute($field);
        $escapedToken = self::escapeAttribute($token);

        return '<input type="hidden" name="' . $escapedName . '" value="' . $escapedToken . '">';
    }

    public static function rotate(ServerRequestInterface $request): string
    {
        $session = SessionMiddleware::sessionFromRequest($request);

        if ($session === null) {
            throw new MissingSessionException('Session is not available in the request');
        }

        return $session->regenerateCsrfToken();
    }

    private static function escapeAttribute(string $value): string
    {
        if ($value !== '' && strspn($value, self::SAFE_ATTRIBUTE_CHARS) === strlen($value)) {
            return $value;
        }

        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function shouldSkip(ServerRequestInterface $request): bool
    {
        if ($this->exceptWildcard) {
            return true;
        }

        if ($this->exceptExact !== [] || $this->exceptGlobs !== []) {
            $path = self::normalizePath($request->getUri()->getPath());

            if (isset($this->exceptExact[$path])) {
                return true;
            }

            foreach ($this->exceptGlobs as $regex) {
                if (preg_match($regex, $path) === 1) {
                    return true;
                }
            }
        }

        if ($this->options->skipWhen === null) {
            return false;
        }

        return ($this->options->skipWhen)($request) === true;
    }

    private function isProtected(ServerRequestInterface $request): bool
    {
        $method = $request->getMethod();

        return isset($this->protectedMethods[$method])
            || isset($this->protectedMethods[strtoupper($method)]);
    }

    private function withTokenAttribute(ServerRequestInterface $request, ?Session $session): ServerRequestInterface
    {
        if ($session === null) {
            return $request;
        }

        return $request->withAttribute(CsrfToken::class, new CsrfToken($session->csrfToken()));
    }

    private function extractToken(ServerRequestInterface $request, string &$reason): ?string
    {
        $headerName = $this->options->headerName;
        $line = $request->getHeaderLine($headerName);

        if ($line !== '') {
            if (str_contains($line, ',')) {
                $headerValues = $request->getHeader($headerName);

                if (count($headerValues) > 1) {
                    $reason = self::REASON_AMBIGUOUS_TOKEN;

                    return null;
                }
            }

            return $line;
        }

        if ($request->hasHeader($headerName)) {
            $reason = self::REASON_MISSING_TOKEN;

            return null;
        }

        $value = $this->extractBodyField($request);

        if ($value === null || $value === '') {
            $reason = self::REASON_MISSING_TOKEN;

            return null;
        }

        if (!is_string($value)) {
            $reason = self::REASON_AMBIGUOUS_TOKEN;

            return null;
        }

        return $value;
    }

    private function extractBodyField(ServerRequestInterface $request): mixed
    {
        $mediaType = $this->mediaType($request);
        $field = $this->options->fieldName;

        if ($mediaType === 'application/x-www-form-urlencoded' || $mediaType === 'multipart/form-data') {
            $parsed = $request->getParsedBody();

            if (is_array($parsed)) {
                return $parsed[$field] ?? null;
            }

            if ($mediaType === 'application/x-www-form-urlencoded' && $parsed === null) {
                $params = [];
                parse_str($this->bodyContents($request), $params);

                return $params[$field] ?? null;
            }

            return null;
        }

        if (!$this->options->acceptJsonToken) {
            return null;
        }

        if ($mediaType !== 'application/json' && !str_ends_with($mediaType, '+json')) {
            return null;
        }

        $parsed = $request->getParsedBody();

        if (is_array($parsed)) {
            return $parsed[$field] ?? null;
        }

        if ($parsed instanceof \stdClass) {
            return $parsed->{$field} ?? null;
        }

        if ($parsed !== null) {
            return null;
        }

        $decoded = json_decode($this->bodyContents($request), true);

        return is_array($decoded) ? ($decoded[$field] ?? null) : null;
    }

    private function mediaType(ServerRequestInterface $request): string
    {
        $header = $request->getHeaderLine('Content-Type');

        if ($header === '') {
            return '';
        }

        $semicolon = strpos($header, ';');

        if ($semicolon !== false) {
            $header = substr($header, 0, $semicolon);
        }

        return strtolower(trim($header));
    }

    private function bodyContents(ServerRequestInterface $request): string
    {
        $body = $request->getBody();
        $position = null;

        if ($body->isSeekable()) {
            try {
                $position = $body->tell();
            } catch (Throwable) {
                $position = null;
            }

            if ($position !== null && $position !== 0) {
                try {
                    $body->rewind();
                } catch (Throwable $error) {
                    \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
                }
            }
        }

        try {
            return (string) $body;
        } finally {
            if ($position !== null && $body->isSeekable()) {
                try {
                    $body->seek($position);
                } catch (Throwable $error) {
                    \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
                }
            }
        }
    }

    private static function normalizePath(string $path): string
    {
        if ($path === '') {
            return '/';
        }

        $decoded = str_replace('\\', '/', rawurldecode($path));
        $trailingSlash = str_ends_with($decoded, '/');
        $segments = [];
        $parts = explode('/', $decoded);

        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                array_pop($segments);
                continue;
            }

            $segments[] = $part;
        }

        $normalized = '/' . implode('/', $segments);

        if ($trailingSlash && $normalized !== '/') {
            $normalized .= '/';
        }

        return $normalized;
    }

    private function fail(ServerRequestInterface $request, ?string $providedToken, string $reason): ResponseInterface
    {
        if ($this->failureHandler !== null) {
            $response = ($this->failureHandler)($request, $providedToken, $reason);

            if (!$response instanceof ResponseInterface) {
                throw new CsrfException('CSRF failure handler must return a ResponseInterface');
            }

            return $response;
        }

        return new Response(
            $this->options->failureStatusCode,
            ['Content-Type' => 'text/plain; charset=utf-8'],
            $this->options->failureMessage,
        );
    }
}
