<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use Renesans\Webhooks\Exception\InvalidWebhookEndpointException;

final readonly class WebhookEndpoint
{
    /** @var list<string> */
    public array $events;

    /** @var array<string, string> */
    public array $headers;

    public string $url;

    /**
     * @var array<string, true>
     */
    private const array FORBIDDEN_HEADERS = [
        'host' => true,
        'content-length' => true,
        'content-type' => true,
        'transfer-encoding' => true,
        'connection' => true,
        'upgrade' => true,
        'expect' => true,
        'te' => true,
        'trailer' => true,
        'keep-alive' => true,
        'proxy-authorization' => true,
        'proxy-authenticate' => true,
        'proxy-connection' => true,
        'x-webhook-id' => true,
        'x-webhook-timestamp' => true,
        'x-webhook-signature' => true,
        'x-webhook-event' => true,
    ];

    /**
     * @param list<string> $events
     * @param array<string, string> $headers
     */
    public function __construct(
        public string $id,
        string $url,
        public WebhookSecret $secret,
        array $events,
        public bool $enabled = true,
        array $headers = [],
        public ?string $description = null,
        public int $createdAt = 0,
        public int $updatedAt = 0,
    ) {
        if (!WebhookId::isValid($id)) {
            throw new InvalidWebhookEndpointException('Webhook endpoint id must be 1-191 characters of [A-Za-z0-9._:-]');
        }

        if ($createdAt < 0 || $updatedAt < 0) {
            throw new InvalidWebhookEndpointException('Webhook endpoint timestamps must not be negative');
        }

        $this->url = self::normalizeUrl($url);
        $this->events = self::normalizeEvents($events);
        $this->headers = self::normalizeHeaders($headers);

        if ($description !== null) {
            if (strlen($description) > 1024) {
                throw new InvalidWebhookEndpointException('Webhook endpoint description must not exceed 1024 characters');
            }

            if (preg_match('/[\x00-\x1F\x7F]/', $description) === 1) {
                throw new InvalidWebhookEndpointException('Webhook endpoint description must not contain control characters');
            }
        }
    }

    public static function normalizeUrl(string $url): string
    {
        if ($url === '' || strlen($url) > 2048) {
            throw new InvalidWebhookEndpointException('Webhook URL must be a non-empty string of at most 2048 characters');
        }

        if (preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            throw new InvalidWebhookEndpointException('Webhook URL must not contain whitespace or control characters');
        }

        if (str_contains($url, '\\') || str_contains($url, '#')) {
            throw new InvalidWebhookEndpointException('Webhook URL must not contain backslashes or fragments');
        }

        $parts = parse_url($url);

        if (!is_array($parts)) {
            throw new InvalidWebhookEndpointException('Malformed webhook URL');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new InvalidWebhookEndpointException('Webhook URL scheme must be http or https');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidWebhookEndpointException('Webhook URL must not contain userinfo');
        }

        if (isset($parts['fragment'])) {
            throw new InvalidWebhookEndpointException('Webhook URL must not contain a fragment');
        }

        $host = (string) ($parts['host'] ?? '');

        if ($host === '') {
            throw new InvalidWebhookEndpointException('Webhook URL must include a host');
        }

        $normalizedHost = self::normalizeHost($host);
        $port = $parts['port'] ?? null;

        if ($port !== null) {
            if ($port < 1) {
                throw new InvalidWebhookEndpointException('Webhook URL port must be between 1 and 65535');
            }

            $defaultPort = $scheme === 'http' ? 80 : 443;

            if ($port === $defaultPort) {
                $port = null;
            }
        }

        $path = (string) ($parts['path'] ?? '');

        if ($path === '') {
            $path = '/';
        } elseif ($path[0] !== '/') {
            throw new InvalidWebhookEndpointException('Webhook URL path must be absolute');
        }

        $query = $parts['query'] ?? null;

        return $scheme . '://' . $normalizedHost
            . ($port !== null ? ':' . $port : '')
            . $path
            . (is_string($query) && $query !== '' ? '?' . $query : '');
    }

    private static function normalizeHost(string $host): string
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $ipv6 = substr($host, 1, -1);

            if (filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                throw new InvalidWebhookEndpointException('Webhook URL contains an invalid IPv6 host');
            }

            return '[' . strtolower($ipv6) . ']';
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $host;
        }

        $normalized = strtolower(rtrim($host, '.'));

        if ($normalized === '' || strlen($normalized) > 253) {
            throw new InvalidWebhookEndpointException('Webhook URL contains an invalid host');
        }

        if (str_contains($normalized, ':') || str_contains($normalized, '[') || str_contains($normalized, ']')) {
            throw new InvalidWebhookEndpointException('Webhook URL contains an invalid host');
        }

        foreach (explode('.', $normalized) as $label) {
            if (preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)$/', $label) !== 1) {
                throw new InvalidWebhookEndpointException('Webhook URL contains an invalid host name');
            }
        }

        return $normalized;
    }

    /**
     * @param array<array-key, mixed> $events
     * @return list<string>
     */
    private static function normalizeEvents(array $events): array
    {
        if ($events === [] || !array_is_list($events)) {
            throw new InvalidWebhookEndpointException('Webhook events must be a non-empty list of event patterns');
        }

        if (count($events) > 100) {
            throw new InvalidWebhookEndpointException('Webhook endpoint cannot subscribe to more than 100 event patterns');
        }

        $normalized = [];
        $seen = [];

        foreach ($events as $pattern) {
            if (!is_string($pattern)) {
                throw new InvalidWebhookEndpointException('Webhook event patterns must be strings');
            }

            WebhookEventMatcher::assertValidPattern($pattern);

            if (isset($seen[$pattern])) {
                throw new InvalidWebhookEndpointException(sprintf("Duplicate webhook event pattern '%s'", $pattern));
            }

            $seen[$pattern] = true;
            $normalized[] = $pattern;
        }

        return $normalized;
    }

    /**
     * @param array<array-key, mixed> $headers
     * @return array<string, string>
     */
    private static function normalizeHeaders(array $headers): array
    {
        if (count($headers) > 32) {
            throw new InvalidWebhookEndpointException('Webhook endpoint cannot define more than 32 custom headers');
        }

        $normalized = [];
        $seen = [];

        foreach ($headers as $name => $value) {
            if (!is_string($name) || $name === '' || strlen($name) > 128) {
                throw new InvalidWebhookEndpointException('Webhook custom header name must be a non-empty string of at most 128 characters');
            }

            if (preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $name) !== 1) {
                throw new InvalidWebhookEndpointException(sprintf("Invalid webhook custom header name '%s'", $name));
            }

            $lower = strtolower($name);

            if (isset(self::FORBIDDEN_HEADERS[$lower])) {
                throw new InvalidWebhookEndpointException(sprintf("Webhook custom header '%s' is not allowed", $name));
            }

            if (isset($seen[$lower])) {
                throw new InvalidWebhookEndpointException(sprintf("Duplicate webhook custom header '%s'", $name));
            }

            if (!is_string($value)) {
                throw new InvalidWebhookEndpointException(sprintf("Webhook custom header '%s' value must be a string", $name));
            }

            if (strlen($value) > 4096) {
                throw new InvalidWebhookEndpointException(sprintf("Webhook custom header '%s' value is too long", $name));
            }

            if (preg_match('/[\r\n\x00]/', $value) === 1) {
                throw new InvalidWebhookEndpointException(sprintf("Webhook custom header '%s' must not contain CR, LF or NUL", $name));
            }

            $seen[$lower] = true;
            $normalized[$name] = trim($value, " \t");
        }

        return $normalized;
    }

    public function matchesEvent(string $event): bool
    {
        return WebhookEventMatcher::matchesAny($this->events, $event);
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function withEnabled(bool $enabled, ?int $updatedAt = null): self
    {
        return new self(
            id: $this->id,
            url: $this->url,
            secret: $this->secret,
            events: $this->events,
            enabled: $enabled,
            headers: $this->headers,
            description: $this->description,
            createdAt: $this->createdAt,
            updatedAt: $updatedAt ?? $this->updatedAt,
        );
    }

    public function withSecret(WebhookSecret $secret, ?int $updatedAt = null): self
    {
        return new self(
            id: $this->id,
            url: $this->url,
            secret: $secret,
            events: $this->events,
            enabled: $this->enabled,
            headers: $this->headers,
            description: $this->description,
            createdAt: $this->createdAt,
            updatedAt: $updatedAt ?? $this->updatedAt,
        );
    }

    /**
     * @param list<string> $events
     */
    public function withEvents(array $events, ?int $updatedAt = null): self
    {
        return new self(
            id: $this->id,
            url: $this->url,
            secret: $this->secret,
            events: $events,
            enabled: $this->enabled,
            headers: $this->headers,
            description: $this->description,
            createdAt: $this->createdAt,
            updatedAt: $updatedAt ?? $this->updatedAt,
        );
    }

    /**
     * @param array<string, string> $headers
     */
    public function withHeaders(array $headers, ?int $updatedAt = null): self
    {
        return new self(
            id: $this->id,
            url: $this->url,
            secret: $this->secret,
            events: $this->events,
            enabled: $this->enabled,
            headers: $headers,
            description: $this->description,
            createdAt: $this->createdAt,
            updatedAt: $updatedAt ?? $this->updatedAt,
        );
    }

    public function withUrl(string $url, ?int $updatedAt = null): self
    {
        return new self(
            id: $this->id,
            url: $url,
            secret: $this->secret,
            events: $this->events,
            enabled: $this->enabled,
            headers: $this->headers,
            description: $this->description,
            createdAt: $this->createdAt,
            updatedAt: $updatedAt ?? $this->updatedAt,
        );
    }

    public function withDescription(?string $description, ?int $updatedAt = null): self
    {
        return new self(
            id: $this->id,
            url: $this->url,
            secret: $this->secret,
            events: $this->events,
            enabled: $this->enabled,
            headers: $this->headers,
            description: $description,
            createdAt: $this->createdAt,
            updatedAt: $updatedAt ?? $this->updatedAt,
        );
    }

    /**
     * Public representation; the secret is included only when explicitly requested
     * for persistence.
     *
     * @return array<string, mixed>
     */
    public function toArray(bool $withSecret = false): array
    {
        $data = [
            'id' => $this->id,
            'url' => $this->url,
            'events' => $this->events,
            'enabled' => $this->enabled,
            'headers' => $this->headers,
            'description' => $this->description,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];

        if ($withSecret) {
            $data['secret'] = $this->secret->reveal();
        } else {
            $data['secret'] = $this->secret->redacted();
        }

        return $data;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $id = $data['id'] ?? null;
        $url = $data['url'] ?? null;
        $secret = $data['secret'] ?? null;
        $events = $data['events'] ?? null;
        $enabled = $data['enabled'] ?? true;
        $headers = $data['headers'] ?? [];
        $description = $data['description'] ?? null;
        $createdAt = $data['created_at'] ?? 0;
        $updatedAt = $data['updated_at'] ?? 0;

        if (!is_string($id)) {
            throw new InvalidWebhookEndpointException("Webhook endpoint 'id' must be a string");
        }

        if (!is_string($url)) {
            throw new InvalidWebhookEndpointException("Webhook endpoint 'url' must be a string");
        }

        $secretValue = WebhookSecret::fromMixed($secret);

        if (!is_array($events) || !array_is_list($events)) {
            throw new InvalidWebhookEndpointException("Webhook endpoint 'events' must be a list of strings");
        }

        $eventPatterns = [];

        foreach ($events as $pattern) {
            if (!is_string($pattern)) {
                throw new InvalidWebhookEndpointException("Webhook endpoint 'events' must contain only strings");
            }

            $eventPatterns[] = $pattern;
        }

        if (!is_bool($enabled)) {
            throw new InvalidWebhookEndpointException("Webhook endpoint 'enabled' must be a boolean");
        }

        if (!is_array($headers)) {
            throw new InvalidWebhookEndpointException("Webhook endpoint 'headers' must be an object");
        }

        $headerMap = [];

        foreach ($headers as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                throw new InvalidWebhookEndpointException("Webhook endpoint 'headers' must map strings to strings");
            }

            $headerMap[$name] = $value;
        }

        if ($description !== null && !is_string($description)) {
            throw new InvalidWebhookEndpointException("Webhook endpoint 'description' must be a string or null");
        }

        if (!is_int($createdAt) || !is_int($updatedAt)) {
            throw new InvalidWebhookEndpointException("Webhook endpoint timestamps must be integers");
        }

        return new self(
            id: $id,
            url: $url,
            secret: $secretValue,
            events: $eventPatterns,
            enabled: $enabled,
            headers: $headerMap,
            description: $description,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
        );
    }
}
