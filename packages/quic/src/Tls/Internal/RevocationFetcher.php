<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

use InvalidArgumentException;

/**
 * Hardened revocation/AIA fetcher for CRL distribution points, AIA and OCSP URLs.
 *
 * By default only HTTPS is allowed, hosts must resolve exclusively to public
 * unicast IP addresses, redirects are rejected, responses are bounded in size
 * and requests are rate limited. `http://` and `file://` (plus private targets)
 * require explicit opt-in for local development or tests.
 */
final class RevocationFetcher implements RevocationTransport
{
    private const int RATE_LIMIT_WINDOW_SECONDS = 60;

    /** @var list<float> */
    private array $requestTimestamps = [];

    private readonly \Closure $clock;

    /**
     * @param (\Closure(): float)|null $clock    optional clock for tests
     * @param mixed                    $resolver optional callable(string) DNS resolver for tests
     */
    public function __construct(
        private readonly float $timeout = 5.0,
        private readonly bool $allowInsecureSchemes = false,
        private readonly bool $allowPrivateNetworks = false,
        private readonly int $maxResponseBytes = 1_048_576,
        private readonly int $maxRedirects = 0,
        private readonly int $maxRequestsPerMinute = 120,
        ?\Closure $clock = null,
        private readonly mixed $resolver = null,
    ) {
        if ($this->timeout <= 0.0 || !\is_finite($this->timeout)) {
            throw new InvalidArgumentException('Revocation fetcher timeout must be positive');
        }

        if ($this->maxResponseBytes < 1) {
            throw new InvalidArgumentException('Revocation fetcher maxResponseBytes must be positive');
        }

        if ($this->maxRedirects < 0) {
            throw new InvalidArgumentException('Revocation fetcher maxRedirects must not be negative');
        }

        if ($this->maxRequestsPerMinute < 1) {
            throw new InvalidArgumentException('Revocation fetcher maxRequestsPerMinute must be positive');
        }

        if ($this->resolver !== null && !\is_callable($this->resolver)) {
            throw new InvalidArgumentException('Revocation fetcher resolver must be callable');
        }

        $this->clock = $clock ?? static fn (): float => \microtime(true);
    }

    public static function http(float $timeout = 5.0): self
    {
        return new self($timeout);
    }

    /**
     * Explicit opt-in for local tests/development: permits http/file schemes
     * and private/loopback/link-local addresses. Never use in production.
     */
    public static function insecureForTests(float $timeout = 5.0): self
    {
        return new self($timeout, allowInsecureSchemes: true, allowPrivateNetworks: true);
    }

    public function __invoke(string $url): ?string
    {
        return $this->fetch($url);
    }

    public function fetch(string $url): ?string
    {
        $target = FetchUrlPolicy::validateNetworkTarget(
            $url,
            $this->allowInsecureSchemes,
            $this->allowPrivateNetworks,
            $this->resolver(),
        );

        if ($target === null) {
            return null;
        }

        if ($target['scheme'] === 'file') {
            return $this->readLocalFile($target['path']);
        }

        return $this->requestWithRedirects('GET', $url, null, [], $this->resolver());
    }

    public function fetchOcsp(string $url, string $requestDer): ?string
    {
        $target = FetchUrlPolicy::validateNetworkTarget(
            $url,
            $this->allowInsecureSchemes,
            $this->allowPrivateNetworks,
            $this->resolver(),
        );

        if ($target === null) {
            return null;
        }

        if ($target['scheme'] === 'file') {
            return $this->readLocalFile($target['path']);
        }

        if ($requestDer === '') {
            return null;
        }

        $headers = [
            'Content-Type: application/ocsp-request',
            'Accept: application/ocsp-response',
        ];
        $data = $this->requestWithRedirects('POST', $url, $requestDer, $headers, $this->resolver());

        if (\is_string($data) && $data !== '') {
            return $data;
        }

        return $this->fetch(\rtrim($url, '/') . '/' . \rawurlencode(\base64_encode($requestDer)));
    }

    /**
     * @return (callable(string): mixed)|null
     */
    private function resolver(): ?callable
    {
        if ($this->resolver === null) {
            return null;
        }

        $resolver = $this->resolver;

        return $resolver;
    }

    private function readLocalFile(string $path): ?string
    {
        if (!$this->allowInsecureSchemes || !\is_file($path) || !\is_readable($path)) {
            return null;
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $size = @\filesize($path);

        if (\is_int($size) && $size > $this->maxResponseBytes) {
            return null;
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $handle = @\fopen($path, 'rb');

        if ($handle === false) {
            return null;
        }

        try {
            $data = \stream_get_contents($handle, $this->maxResponseBytes + 1);
        } finally {
            \fclose($handle);
        }

        if (!\is_string($data) || \strlen($data) > $this->maxResponseBytes) {
            return null;
        }

        return $data;
    }

    /**
     * @param list<string> $headers
     * @param (callable(string): mixed)|null $resolver
     */
    private function requestWithRedirects(
        string $method,
        string $url,
        ?string $body,
        array $headers,
        ?callable $resolver,
    ): ?string {
        $currentUrl = $url;
        $currentMethod = $method;
        $currentBody = $body;
        $currentHeaders = $headers;

        for ($hop = 0; $hop <= $this->maxRedirects; $hop++) {
            $response = $this->performHttpRequest(
                $currentMethod,
                $currentUrl,
                $currentBody,
                $currentHeaders,
                $resolver,
            );

            if ($response === null) {
                return null;
            }

            $status = $response['status'];

            if ($status >= 300 && $status < 400) {
                if ($this->maxRedirects === 0 || $hop >= $this->maxRedirects || $response['location'] === null) {
                    return null;
                }

                $currentUrl = self::resolveRedirect($currentUrl, $response['location']);

                if ($currentUrl === null) {
                    return null;
                }

                $nextTarget = FetchUrlPolicy::validateNetworkTarget(
                    $currentUrl,
                    $this->allowInsecureSchemes,
                    $this->allowPrivateNetworks,
                    $resolver,
                );

                if ($nextTarget === null || $nextTarget['scheme'] === 'file') {
                    return null;
                }

                if ($status === 303 || (($status === 301 || $status === 302) && $currentMethod === 'POST')) {
                    $currentMethod = 'GET';
                    $currentBody = null;
                    $currentHeaders = [];
                }

                continue;
            }

            if ($status < 200 || $status >= 300) {
                return null;
            }

            return $response['body'];
        }

        return null;
    }

    /**
     * @param list<string> $headers
     * @param (callable(string): mixed)|null $resolver
     * @return array{status: int, location: ?string, body: string}|null
     */
    private function performHttpRequest(
        string $method,
        string $url,
        ?string $body,
        array $headers,
        ?callable $resolver,
    ): ?array {
        $target = FetchUrlPolicy::validateNetworkTarget(
            $url,
            $this->allowInsecureSchemes,
            $this->allowPrivateNetworks,
            $resolver,
        );

        if ($target === null || $target['scheme'] === 'file' || $target['ip'] === null) {
            return null;
        }

        if (!$this->acquireRateLimitSlot()) {
            return null;
        }

        $ip = $target['ip'];
        $connectHost = \str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        $defaultPort = $target['scheme'] === 'https' ? 443 : 80;
        $portSuffix = $target['port'] !== $defaultPort ? ':' . $target['port'] : '';
        $pinnedUrl = $target['scheme'] . '://' . $connectHost . $portSuffix . $target['path'] . $target['query'];
        $host = $target['host'];
        $hostHeader = \str_contains($host, ':') ? '[' . $host . ']' : $host;

        if ($target['port'] !== $defaultPort) {
            $hostHeader .= ':' . $target['port'];
        }

        $headerLines = [
            'Host: ' . $hostHeader,
            'User-Agent: Renesans-QUIC-RevocationFetcher',
            'Connection: close',
        ];

        foreach ($headers as $header) {
            $headerLines[] = $header;
        }

        if ($body !== null) {
            $headerLines[] = 'Content-Length: ' . \strlen($body);
        }

        $httpOptions = [
            'method' => $method,
            'timeout' => $this->timeout,
            'follow_location' => 0,
            'max_redirects' => 0,
            'ignore_errors' => true,
            'header' => \implode("\r\n", $headerLines) . "\r\n",
        ];

        if ($body !== null) {
            $httpOptions['content'] = $body;
        }

        $context = \stream_context_create([
            'http' => $httpOptions,
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'peer_name' => $host,
                'SNI_enabled' => true,
            ],
        ]);

        \http_clear_last_response_headers();
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $handle = @\fopen($pinnedUrl, 'rb', false, $context);

        if ($handle === false) {
            return null;
        }

        $responseHeaders = \http_get_last_response_headers() ?? [];

        try {
            $data = '';

            while (!\feof($handle)) {
                $chunk = \fread($handle, 8192);

                if ($chunk === false) {
                    return null;
                }

                $data .= $chunk;

                if (\strlen($data) > $this->maxResponseBytes) {
                    return null;
                }
            }
        } finally {
            \fclose($handle);
        }

        $status = null;
        $location = null;

        foreach ($responseHeaders as $header) {
            if (\preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $matches) === 1) {
                $status = (int) $matches[1];

                continue;
            }

            if (\stripos($header, 'Location:') === 0) {
                $location = \trim(\substr($header, \strlen('Location:')));
            }
        }

        if ($status === null) {
            return null;
        }

        return ['status' => $status, 'location' => $location, 'body' => $data];
    }

    private function acquireRateLimitSlot(): bool
    {
        $now = ($this->clock)();
        $cutoff = $now - self::RATE_LIMIT_WINDOW_SECONDS;
        $this->requestTimestamps = \array_values(\array_filter(
            $this->requestTimestamps,
            static fn (float $timestamp): bool => $timestamp > $cutoff,
        ));

        if (\count($this->requestTimestamps) >= $this->maxRequestsPerMinute) {
            return false;
        }

        $this->requestTimestamps[] = $now;

        return true;
    }

    private static function resolveRedirect(string $baseUrl, string $location): ?string
    {
        $location = \trim($location);

        if ($location === '' || \preg_match('/[\x00-\x20\x7f]/', $location) === 1) {
            return null;
        }

        if (\preg_match('#^[a-z][a-z0-9+.-]*://#i', $location) === 1) {
            return $location;
        }

        $base = \parse_url($baseUrl);

        if (!\is_array($base) || !isset($base['scheme'], $base['host'])) {
            return null;
        }

        $scheme = (string) $base['scheme'];
        $host = (string) $base['host'];

        if (\str_starts_with($location, '//')) {
            return $scheme . ':' . $location;
        }

        $port = isset($base['port']) ? ':' . (int) $base['port'] : '';

        if (\str_starts_with($location, '/')) {
            return $scheme . '://' . $host . $port . $location;
        }

        $basePath = (string) ($base['path'] ?? '/');
        $directory = \substr($basePath, 0, (int) \strrpos($basePath, '/') + 1);

        return $scheme . '://' . $host . $port . $directory . $location;
    }
}
