<?php

declare(strict_types=1);

namespace Renesans\Testing;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\DI\ApplicationContextInterface;
use Renesans\Auth\UserInterface;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieJar;
use Renesans\Cookie\CookieParser;
use Renesans\Http\MiddlewareDispatcher;
use Renesans\Http\Router;
use Renesans\Session\Session;
use RuntimeException;
use Throwable;

class TestClient
{
    private const string HEADER_TOKEN_PATTERN = "/^[!#$%&'*+\\-.^_`|~0-9A-Za-z]+$/";

    private readonly MiddlewareDispatcher $dispatcher;

    private readonly CookieJar $cookieJar;

    private readonly CookieParser $cookieParser;

    private readonly string $baseUri;

    private readonly TestClock $clock;

    /**
     * @var array<string, array{name: string, value: string}>
     */
    private array $defaultHeaders = [];

    /**
     * @var array<string, mixed>
     */
    private array $defaultServerParams = [];

    private ?string $csrfEndpoint;

    private string $csrfEndpointPath;

    private string $csrfHeader;

    private bool $autoCsrf;

    private ?string $csrfToken = null;

    private bool $fetchingCsrf = false;

    private bool $csrfTokenAuto = false;

    private ?Session $session = null;

    private ?AuthTestKit $auth = null;

    private ?TestResponse $lastResponse = null;

    private ?ServerRequestInterface $lastRequest = null;

    /**
     * @param RequestHandlerInterface|callable(ServerRequestInterface): mixed $handler
     * @param list<MiddlewareInterface|callable> $middleware
     */
    public function __construct(
        RequestHandlerInterface|callable $handler,
        array $middleware = [],
        string $baseUri = 'http://localhost',
        ?TestClock $clock = null,
        ?string $csrfEndpoint = null,
        string $csrfHeader = 'X-CSRF-Token',
        bool $autoCsrf = false,
    ) {
        $normalizedBaseUri = rtrim($baseUri, '/');

        if ($normalizedBaseUri === '') {
            throw new InvalidArgumentException('Base URI must not be empty');
        }

        if (trim($csrfHeader) === '' || preg_match(self::HEADER_TOKEN_PATTERN, $csrfHeader) !== 1) {
            throw new InvalidArgumentException('Invalid CSRF header name');
        }

        $this->baseUri = $normalizedBaseUri;
        $this->clock = $clock ?? new TestClock();
        $this->csrfHeader = $csrfHeader;
        $this->autoCsrf = $autoCsrf;
        $this->csrfEndpoint = self::normalizeEndpoint($csrfEndpoint);
        $this->csrfEndpointPath = $this->csrfEndpoint === null ? '' : self::endpointPath($this->csrfEndpoint);
        $this->cookieJar = new CookieJar();
        $this->cookieParser = new CookieParser();
        $this->dispatcher = (new MiddlewareDispatcher($handler))->withMiddleware(...$middleware);
    }

    /**
     * @param RequestHandlerInterface|callable(ServerRequestInterface): mixed $handler
     * @param list<MiddlewareInterface|callable> $middleware
     */
    public static function fromHandler(
        RequestHandlerInterface|callable $handler,
        array $middleware = [],
        string $baseUri = 'http://localhost',
        ?TestClock $clock = null,
        ?string $csrfEndpoint = null,
        string $csrfHeader = 'X-CSRF-Token',
        bool $autoCsrf = false,
    ): self {
        return new self($handler, $middleware, $baseUri, $clock, $csrfEndpoint, $csrfHeader, $autoCsrf);
    }

    /**
     * @param list<MiddlewareInterface|callable> $middleware
     */
    public static function fromRouter(
        Router $router,
        array $middleware = [],
        string $baseUri = 'http://localhost',
        ?TestClock $clock = null,
        ?string $csrfEndpoint = null,
        string $csrfHeader = 'X-CSRF-Token',
        bool $autoCsrf = false,
    ): self {
        return new self($router, $middleware, $baseUri, $clock, $csrfEndpoint, $csrfHeader, $autoCsrf);
    }

    /**
     * @param list<MiddlewareInterface|callable> $middleware
     */
    public static function fromApplication(
        ApplicationContextInterface $app,
        array $middleware = [],
        string $baseUri = 'http://localhost',
        ?TestClock $clock = null,
        ?string $csrfEndpoint = null,
        string $csrfHeader = 'X-CSRF-Token',
        bool $autoCsrf = false,
    ): self {
        if (!$app->isBooted()) {
            $app->boot();
        }

        $handler = self::resolveApplicationHandler($app);
        $resolvedMiddleware = [];
        $configured = $app->config('http.middleware', []);

        if (!is_array($configured)) {
            throw new InvalidArgumentException("Configuration 'http.middleware' must be an array");
        }

        foreach ($configured as $item) {
            $resolvedMiddleware[] = self::resolveApplicationMiddleware($app, $item);
        }

        foreach ($middleware as $item) {
            $resolvedMiddleware[] = $item;
        }

        return new self(
            $handler,
            $resolvedMiddleware,
            $baseUri,
            $clock,
            $csrfEndpoint,
            $csrfHeader,
            $autoCsrf,
        );
    }

    public function withHeader(string $name, string $value): static
    {
        $this->defaultHeaders[strtolower($name)] = ['name' => $name, 'value' => $value];

        return $this;
    }

    /**
     * @param array<string, string> $headers
     */
    public function withHeaders(array $headers): static
    {
        foreach ($headers as $name => $value) {
            $this->withHeader($name, $value);
        }

        return $this;
    }

    public function withoutHeader(string $name): static
    {
        unset($this->defaultHeaders[strtolower($name)]);

        return $this;
    }

    public function withServerParam(string $name, mixed $value): static
    {
        $this->defaultServerParams[$name] = $value;

        return $this;
    }

    /**
     * @param array<string, mixed> $serverParams
     */
    public function withServerParams(array $serverParams): static
    {
        $this->defaultServerParams = array_replace($this->defaultServerParams, $serverParams);

        return $this;
    }

    /**
     * @param array<string, string|Cookie> $cookies
     */
    public function withCookies(array $cookies): static
    {
        foreach ($cookies as $name => $cookie) {
            if ($cookie instanceof Cookie) {
                $this->cookieJar->set($cookie);

                continue;
            }

            $this->cookieJar->set(new Cookie($name, $cookie, httpOnly: true, secure: false));
        }

        return $this;
    }

    public function withCookie(string|Cookie $name, ?string $value = null): static
    {
        if ($name instanceof Cookie) {
            $this->cookieJar->set($name);

            return $this;
        }

        if ($value === null) {
            throw new InvalidArgumentException('Cookie value is required when cookie name is a string');
        }

        $this->cookieJar->set(new Cookie($name, $value, httpOnly: true, secure: false));

        return $this;
    }

    public function clearCookies(): static
    {
        $this->cookieJar->clear();

        return $this;
    }

    public function withSession(?Session $session): static
    {
        $this->session = $session;

        return $this;
    }

    public function withAuth(AuthTestKit $auth): static
    {
        $this->auth = $auth;

        return $this;
    }

    public function withCsrf(
        ?string $endpoint = '/auth/csrf',
        ?string $header = null,
        bool $auto = true,
    ): static {
        if ($header !== null) {
            if (trim($header) === '' || preg_match(self::HEADER_TOKEN_PATTERN, $header) !== 1) {
                throw new InvalidArgumentException('Invalid CSRF header name');
            }

            $this->csrfHeader = $header;
        }

        $this->csrfEndpoint = self::normalizeEndpoint($endpoint);
        $this->autoCsrf = $auto;

        if ($this->csrfEndpoint === null) {
            $this->csrfToken = null;
            $this->csrfTokenAuto = false;
        }

        $endpointPath = $this->csrfEndpoint === null ? '' : self::endpointPath($this->csrfEndpoint);
        $this->csrfEndpointPath = $endpointPath;

        return $this;
    }

    public function withCsrfToken(?string $token): static
    {
        $this->csrfToken = $token;
        $this->csrfTokenAuto = false;

        return $this;
    }

    public function csrfToken(): ?string
    {
        return $this->csrfToken;
    }

    public function csrfHeader(): string
    {
        return $this->csrfHeader;
    }

    public function builder(string $method, string $uri): RequestBuilder
    {
        $builder = new RequestBuilder($method, $uri, $this->baseUri);

        if ($this->defaultServerParams !== []) {
            $builder->withServerParams($this->defaultServerParams);
        }

        return $builder;
    }

    /**
     * @param array<string, string> $headers
     */
    public function get(string $uri, array $headers = []): TestResponse
    {
        return $this->send($this->builder('GET', $uri)->withHeaders($headers));
    }

    /**
     * @param array<string, string> $headers
     */
    public function head(string $uri, array $headers = []): TestResponse
    {
        return $this->send($this->builder('HEAD', $uri)->withHeaders($headers));
    }

    /**
     * @param array<string, mixed>|string $data
     * @param array<string, string> $headers
     */
    public function post(string $uri, array|string $data = [], array $headers = []): TestResponse
    {
        return $this->send($this->bodyBuilder('POST', $uri, $data, $headers, true));
    }

    /**
     * @param array<string, mixed>|string $data
     * @param array<string, string> $headers
     */
    public function put(string $uri, array|string $data = [], array $headers = []): TestResponse
    {
        return $this->send($this->bodyBuilder('PUT', $uri, $data, $headers, true));
    }

    /**
     * @param array<string, mixed>|string $data
     * @param array<string, string> $headers
     */
    public function patch(string $uri, array|string $data = [], array $headers = []): TestResponse
    {
        return $this->send($this->bodyBuilder('PATCH', $uri, $data, $headers, true));
    }

    /**
     * @param array<string, mixed>|string $data
     * @param array<string, string> $headers
     */
    public function delete(string $uri, array|string $data = [], array $headers = []): TestResponse
    {
        return $this->send($this->bodyBuilder('DELETE', $uri, $data, $headers, false));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     */
    public function json(string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->send(
            $this->builder($method, $uri)
                ->withJson($data)
                ->withHeaders($headers),
        );
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     */
    public function postJson(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->json('POST', $uri, $data, $headers);
    }

    /**
     * @param array<string, mixed>|string $data
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     * @param array<string, mixed> $serverParams
     */
    public function request(
        string $method,
        string $uri,
        array|string $data = [],
        array $headers = [],
        array $cookies = [],
        array $serverParams = [],
    ): TestResponse {
        $builder = $this->bodyBuilder($method, $uri, $data, $headers, true)
            ->withCookies($cookies)
            ->withServerParams($serverParams);

        return $this->send($builder);
    }

    public function send(RequestBuilder|ServerRequestInterface $request): TestResponse
    {
        $psrRequest = $request instanceof RequestBuilder ? $request->build() : $request;
        $psrRequest = $this->prepareRequest($psrRequest);
        $psrRequest = $this->rewindBody($psrRequest);
        $response = $this->dispatcher->handle($psrRequest);
        $this->lastRequest = $psrRequest;
        $testResponse = new TestResponse($response);
        $this->lastResponse = $testResponse;
        $this->storeResponseCookies($response);

        $isCsrfFetch = $this->csrfEndpoint !== null
            && strtoupper($psrRequest->getMethod()) === 'GET'
            && $this->isCsrfEndpoint($psrRequest->getUri());

        if ($isCsrfFetch) {
            $token = $this->extractCsrfToken($testResponse);

            if ($token !== null) {
                $this->csrfToken = $token;
            }
        } elseif (
            $this->autoCsrf
            && $this->csrfTokenAuto
            && $response->hasHeader('Set-Cookie')
        ) {
            $this->csrfToken = null;
            $this->csrfTokenAuto = false;
        }

        return $testResponse;
    }

    public function sendRequest(ServerRequestInterface $request): TestResponse
    {
        return $this->send($request);
    }

    public function lastResponse(): ?TestResponse
    {
        return $this->lastResponse;
    }

    public function lastRequest(): ?ServerRequestInterface
    {
        return $this->lastRequest;
    }

    /**
     * @return list<Cookie>
     */
    public function cookies(): array
    {
        $now = $this->clock->now();
        $cookies = [];

        foreach ($this->cookieJar->all() as $cookie) {
            if (!$cookie->isExpired($now)) {
                $cookies[] = $cookie;
            }
        }

        return $cookies;
    }

    public function cookie(string $name): ?Cookie
    {
        $found = null;
        $now = $this->clock->now();

        foreach ($this->cookieJar->all() as $cookie) {
            if ($cookie->name === $name && !$cookie->isExpired($now)) {
                $found = $cookie;
            }
        }

        return $found;
    }

    public function loginAs(UserInterface $user, bool $remember = false): static
    {
        if ($this->auth !== null) {
            $this->auth->login($this, $user, $remember);

            return $this;
        }

        $session = $this->session ?? new Session(bin2hex(random_bytes(32)));
        $session->set('auth.user_id', $user->getAuthIdentifier());
        $this->session = $session;

        return $this;
    }

    public function asUser(UserInterface $user, bool $remember = false): static
    {
        return $this->loginAs($user, $remember);
    }

    public function withRememberCookie(UserInterface $user): static
    {
        if ($this->auth === null) {
            throw new RuntimeException('AuthTestKit is required to issue remember-me cookies');
        }

        $this->auth->remember($this, $user);

        return $this;
    }

    /**
     * @param array<string, mixed>|string $data
     * @param array<string, string> $headers
     */
    private function bodyBuilder(
        string $method,
        string $uri,
        array|string $data,
        array $headers,
        bool $emptyArrayIsForm,
    ): RequestBuilder {
        $builder = $this->builder($method, $uri)->withHeaders($headers);

        if (is_string($data)) {
            return $builder->withRaw($data);
        }

        if ($data !== [] || $emptyArrayIsForm) {
            return $builder->withForm($data);
        }

        return $builder;
    }

    private function prepareRequest(ServerRequestInterface $request): ServerRequestInterface
    {
        foreach ($this->defaultHeaders as $entry) {
            if (!$request->hasHeader($entry['name'])) {
                $request = $request->withHeader($entry['name'], $entry['value']);
            }
        }

        if ($this->session !== null && $request->getAttribute(Session::class) === null) {
            $request = $request->withAttribute(Session::class, $this->session);
        }

        if ($this->needsCsrfFetch($request)) {
            $this->fetchCsrfToken();
        }

        $request = $this->applyCookies($request);
        $request = $this->applyCsrf($request);

        return $request;
    }

    private function applyCookies(ServerRequestInterface $request): ServerRequestInterface
    {
        if (!$request->hasHeader('Cookie') && $request->getCookieParams() === [] && $this->cookieJar->all() === []) {
            return $request;
        }

        $requestCookies = $this->cookieParser->fromRequest($request);
        $jarCookies = $this->cookiesForUri($request->getUri(), $requestCookies);

        if ($jarCookies === []) {
            $cookies = $requestCookies;
        } elseif ($requestCookies === []) {
            $cookies = $jarCookies;
        } else {
            $cookies = array_replace($jarCookies, $requestCookies);
        }

        if ($cookies === []) {
            return $request;
        }

        $parts = [];

        foreach ($cookies as $name => $value) {
            $parts[] = $name . '=' . rawurlencode($value);
        }

        return $request
            ->withHeader('Cookie', implode('; ', $parts))
            ->withCookieParams($cookies);
    }

    /**
     * @param array<string, string> $explicit
     * @return array<string, string>
     */
    private function cookiesForUri(UriInterface $uri, array $explicit): array
    {
        $jar = $this->cookieJar->all();

        if ($jar === []) {
            return [];
        }

        $now = $this->clock->now();
        $path = $uri->getPath() === '' ? '/' : $uri->getPath();
        $host = strtolower($uri->getHost());
        $https = strtolower($uri->getScheme()) === 'https';
        $selected = [];

        foreach ($jar as $cookie) {
            if ($cookie->isExpired($now)) {
                continue;
            }

            if ($cookie->secure && !$https) {
                continue;
            }

            if (!$this->domainMatches($host, $cookie->domain)) {
                continue;
            }

            if (!$this->pathMatches($path, $cookie->path)) {
                continue;
            }

            $existing = $selected[$cookie->name] ?? null;

            if ($existing === null || strlen($cookie->path) > strlen($existing->path)) {
                $selected[$cookie->name] = $cookie;
            }
        }

        $result = [];

        foreach ($selected as $name => $cookie) {
            if (!array_key_exists($name, $explicit)) {
                $result[$name] = $cookie->value;
            }
        }

        return $result;
    }

    private function needsCsrfFetch(ServerRequestInterface $request): bool
    {
        $method = strtoupper($request->getMethod());

        if ($method === 'GET' || $method === 'HEAD' || $method === 'OPTIONS' || $method === 'TRACE') {
            return false;
        }

        if ($request->hasHeader($this->csrfHeader) || $this->csrfToken !== null || !$this->autoCsrf) {
            return false;
        }

        return $this->csrfEndpoint !== null
            && !$this->isCsrfEndpoint($request->getUri())
            && !$this->fetchingCsrf;
    }

    private function applyCsrf(ServerRequestInterface $request): ServerRequestInterface
    {
        $method = strtoupper($request->getMethod());

        if ($method === 'GET' || $method === 'HEAD' || $method === 'OPTIONS' || $method === 'TRACE') {
            return $request;
        }

        if ($request->hasHeader($this->csrfHeader)) {
            return $request;
        }

        if ($this->csrfToken !== null) {
            return $request->withHeader($this->csrfHeader, $this->csrfToken);
        }

        return $request;
    }

    private function fetchCsrfToken(): void
    {
        if ($this->fetchingCsrf || $this->csrfEndpoint === null) {
            return;
        }

        $this->fetchingCsrf = true;

        try {
            $this->get($this->csrfEndpoint);
            $this->csrfTokenAuto = $this->csrfToken !== null;
        } finally {
            $this->fetchingCsrf = false;
        }
    }

    private function rewindBody(ServerRequestInterface $request): ServerRequestInterface
    {
        $body = $request->getBody();

        if ($body->isSeekable()) {
            try {
                $body->rewind();
            } catch (Throwable) {
                // Best-effort stream rewind/seek for readable test body.
            }
        }

        return $request;
    }

    private function storeResponseCookies(ResponseInterface $response): void
    {
        $now = $this->clock->now();

        foreach ($response->getHeader('Set-Cookie') as $header) {
            $cookie = $this->cookieParser->parseSetCookieHeader($header);

            if ($cookie === null) {
                continue;
            }

            if ($cookie->isDeleted() || $cookie->isExpired($now)) {
                $this->cookieJar->remove($cookie->name, $cookie->path, $cookie->domain);

                continue;
            }

            if ($cookie->maxAge !== null && $cookie->maxAge > 0 && $cookie->expiresAt === null) {
                $cookie = $cookie->withExpiresAt(
                    (new DateTimeImmutable('@' . ($now + $cookie->maxAge)))->setTimezone(new DateTimeZone('UTC')),
                );
            }

            $this->cookieJar->set($cookie);
        }
    }

    private function extractCsrfToken(TestResponse $response): ?string
    {
        $header = trim($response->headerLine($this->csrfHeader));

        if ($header !== '') {
            return $header;
        }

        $body = $response->body();
        $trimmed = ltrim($body);
        $payload = null;

        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            try {
                $payload = $response->json();
            } catch (RuntimeException) {
                $payload = null;
            }
        }

        if (is_array($payload)) {
            foreach (['token', 'csrf_token', 'csrfToken'] as $key) {
                if (isset($payload[$key]) && is_string($payload[$key]) && $payload[$key] !== '') {
                    return $payload[$key];
                }
            }

            if (isset($payload['data']) && is_array($payload['data'])) {
                foreach (['token', 'csrf_token', 'csrfToken'] as $key) {
                    if (isset($payload['data'][$key]) && is_string($payload['data'][$key]) && $payload['data'][$key] !== '') {
                        return $payload['data'][$key];
                    }
                }
            }
        }

        if (stripos($body, 'csrf-token') !== false
            && preg_match('/<meta[^>]+name=["\']csrf-token["\'][^>]+content=["\']([^"\']+)["\']/i', $body, $matches) === 1
        ) {
            return $matches[1];
        }

        if (stripos($body, '_token') !== false
            && preg_match('/name=["\']_token["\'][^>]+value=["\']([^"\']+)["\']/i', $body, $matches) === 1
        ) {
            return $matches[1];
        }

        return null;
    }

    private function isCsrfEndpoint(UriInterface $uri): bool
    {
        if ($this->csrfEndpointPath === '') {
            return false;
        }

        $path = $uri->getPath();

        return ($path === '' ? '/' : $path) === $this->csrfEndpointPath;
    }

    private function domainMatches(string $host, ?string $domain): bool
    {
        if ($domain === null) {
            return true;
        }

        $normalized = strtolower(ltrim($domain, '.'));

        return $host === $normalized || str_ends_with($host, '.' . $normalized);
    }

    private function pathMatches(string $path, string $cookiePath): bool
    {
        if ($cookiePath === '' || $cookiePath === '/') {
            return true;
        }

        if ($path === $cookiePath) {
            return true;
        }

        if (!str_starts_with($path, $cookiePath)) {
            return false;
        }

        return str_ends_with($cookiePath, '/') || ($path[strlen($cookiePath)] ?? '') === '/';
    }

    private static function normalizeEndpoint(?string $endpoint): ?string
    {
        if ($endpoint === null) {
            return null;
        }

        $trimmed = trim($endpoint);

        if ($trimmed === '') {
            throw new InvalidArgumentException('CSRF endpoint must not be empty');
        }

        if (!str_starts_with($trimmed, '/')) {
            throw new InvalidArgumentException('CSRF endpoint must start with "/"');
        }

        return $trimmed;
    }

    private static function endpointPath(string $endpoint): string
    {
        $path = parse_url($endpoint, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? $path : '/';
    }

    private static function resolveApplicationHandler(ApplicationContextInterface $app): RequestHandlerInterface|callable
    {
        $configured = $app->config('http.handler', Router::class);

        if ($configured instanceof RequestHandlerInterface || is_callable($configured)) {
            return $configured;
        }

        if (!is_string($configured) || trim($configured) === '') {
            throw new InvalidArgumentException("Configuration 'http.handler' must be a class or service id");
        }

        $resolved = self::resolveContainerService($app, $configured, 'http.handler');

        if (!$resolved instanceof RequestHandlerInterface && !is_callable($resolved)) {
            throw new InvalidArgumentException(
                "Service '$configured' must implement " . RequestHandlerInterface::class . ' or be callable',
            );
        }

        return $resolved;
    }

    private static function resolveApplicationMiddleware(ApplicationContextInterface $app, mixed $item): MiddlewareInterface|callable
    {
        if ($item instanceof MiddlewareInterface || is_callable($item)) {
            return $item;
        }

        if (!is_string($item) || trim($item) === '') {
            throw new InvalidArgumentException("Configuration 'http.middleware' entries must be classes or service ids");
        }

        $resolved = self::resolveContainerService($app, $item, 'http.middleware');

        if (!$resolved instanceof MiddlewareInterface && !is_callable($resolved)) {
            throw new InvalidArgumentException(
                "Service '$item' must implement " . MiddlewareInterface::class . ' or be callable',
            );
        }

        return $resolved;
    }

    private static function resolveContainerService(ApplicationContextInterface $app, string $id, string $configKey): mixed
    {
        if (!$app->has($id) && !class_exists($id)) {
            throw new InvalidArgumentException("Cannot resolve '$id' from configuration '$configKey'");
        }

        try {
            return $app->get($id);
        } catch (Throwable $error) {
            throw new InvalidArgumentException("Cannot resolve '$id' from configuration '$configKey'", 0, $error);
        }
    }
}
