<?php

declare(strict_types=1);

namespace Skeleton\Tests\Support;

use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Cookie\CookieParser;
use Renesans\Database\CoroutineRunner;
use Renesans\EventLoop\EventLoop;
use Renesans\Http\Message\ServerRequest;
use RuntimeException;

final class ApiTestClient
{
    /**
     * @var array<string, string>
     */
    private array $cookies = [];

    private readonly CookieParser $cookieParser;

    public function __construct(
        private readonly RequestHandlerInterface $pipeline,
        private readonly EventLoop $loop,
    ) {
        $this->cookieParser = new CookieParser();
    }

    /**
     * @param array<string, mixed>|null $json
     * @param array<string, string> $headers
     */
    public function request(
        string $method,
        string $path,
        ?array $json = null,
        array $headers = [],
        ?string $remoteIp = null,
    ): ResponseInterface {
        $body = null;

        if ($json !== null) {
            $body = json_encode($json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $hasContentType = false;

            foreach (array_keys($headers) as $name) {
                if (strtolower($name) === 'content-type') {
                    $hasContentType = true;
                    break;
                }
            }

            if (!$hasContentType) {
                $headers['Content-Type'] = 'application/json';
            }
        }

        return $this->send($method, $path, $body, $headers, $remoteIp);
    }

    /**
     * @param array<string, string> $headers
     */
    public function requestRaw(
        string $method,
        string $path,
        string $body,
        array $headers = [],
        ?string $remoteIp = null,
    ): ResponseInterface {
        return $this->send($method, $path, $body, $headers, $remoteIp);
    }

    public function csrfToken(): string
    {
        $response = $this->request('GET', '/auth/csrf');
        $payload = self::decode($response);

        if (!is_string($payload['csrf_token'] ?? null) || $payload['csrf_token'] === '') {
            throw new RuntimeException('CSRF token is missing in response.');
        }

        return $payload['csrf_token'];
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public function withCsrf(array $headers = []): array
    {
        return array_merge(['X-CSRF-Token' => $this->csrfToken()], $headers);
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    public function setCookie(string $name, string $value): void
    {
        $this->cookies[$name] = $value;
    }

    public function removeCookie(string $name): void
    {
        unset($this->cookies[$name]);
    }

    public function clearCookies(): void
    {
        $this->cookies = [];
    }

    /**
     * @return array<string, mixed>
     */
    public static function decode(ResponseInterface $response): array
    {
        try {
            $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Response body is not valid JSON: ' . $exception->getMessage(), 0, $exception);
        }

        if (!is_array($payload)) {
            throw new RuntimeException('Response JSON must be an object.');
        }

        /** @var array<string, mixed> $payload */
        return $payload;
    }

    /**
     * @param array<string, string> $headers
     */
    private function send(
        string $method,
        string $path,
        ?string $body,
        array $headers,
        ?string $remoteIp,
    ): ResponseInterface {
        $request = new ServerRequest(
            $method,
            'http://localhost' . $path,
            $headers,
            $body,
            '1.1',
            ['REMOTE_ADDR' => $remoteIp ?? '127.0.0.1'],
        );
        $request = $request->withCookieParams($this->cookies);
        $pipeline = $this->pipeline;
        $response = CoroutineRunner::run(
            static function () use ($pipeline, $request): ResponseInterface {
                return $pipeline->handle($request);
            },
            $this->loop,
        );
        $this->ingestCookies($response);

        return $response;
    }

    private function ingestCookies(ResponseInterface $response): void
    {
        foreach ($response->getHeader('Set-Cookie') as $header) {
            $cookie = $this->cookieParser->parseSetCookieHeader($header);

            if ($cookie === null) {
                continue;
            }

            if ($cookie->isDeleted() || $cookie->maxAge === 0 || ($cookie->value === '' && $cookie->maxAge !== null && $cookie->maxAge <= 0)) {
                unset($this->cookies[$cookie->name]);
                continue;
            }

            $this->cookies[$cookie->name] = $cookie->value;
        }
    }
}
