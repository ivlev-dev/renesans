<?php

declare(strict_types=1);

namespace Renesans\OpenApi;

use InvalidArgumentException;

final class SecurityScheme
{
    /**
     * @param array<string, mixed> $data
     */
    private function __construct(
        private readonly array $data,
    ) {
    }

    public static function apiKey(string $name, string $in = 'header', ?string $description = null): self
    {
        if ($name === '') {
            throw new InvalidArgumentException('API key name must not be empty');
        }

        if (!in_array($in, ['query', 'header', 'cookie'], true)) {
            throw new InvalidArgumentException('API key location must be query, header or cookie');
        }

        return new self([
            'type' => 'apiKey',
            'name' => $name,
            'in' => $in,
            'description' => $description,
        ]);
    }

    public static function http(string $scheme, ?string $bearerFormat = null, ?string $description = null): self
    {
        if ($scheme === '') {
            throw new InvalidArgumentException('HTTP security scheme must not be empty');
        }

        $data = [
            'type' => 'http',
            'scheme' => $scheme,
            'description' => $description,
        ];

        if ($bearerFormat !== null) {
            $data['bearerFormat'] = $bearerFormat;
        }

        return new self($data);
    }

    public static function bearer(?string $bearerFormat = null, ?string $description = null): self
    {
        return self::http('bearer', $bearerFormat, $description);
    }

    public static function basic(?string $description = null): self
    {
        return self::http('basic', null, $description);
    }

    /**
     * @param array<string, array<string, mixed>> $flows
     */
    public static function oauth2(array $flows, ?string $description = null): self
    {
        if ($flows === []) {
            throw new InvalidArgumentException('OAuth2 flows must not be empty');
        }

        return new self([
            'type' => 'oauth2',
            'flows' => $flows,
            'description' => $description,
        ]);
    }

    public static function oidc(string $openIdConnectUrl, ?string $description = null): self
    {
        if ($openIdConnectUrl === '') {
            throw new InvalidArgumentException('OpenID Connect URL must not be empty');
        }

        return new self([
            'type' => 'openIdConnect',
            'openIdConnectUrl' => $openIdConnectUrl,
            'description' => $description,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = $this->data;

        if (array_key_exists('description', $data) && $data['description'] === null) {
            unset($data['description']);
        }

        return $data;
    }
}
