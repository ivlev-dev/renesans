<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Tests\Support;

use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\Response;
use Renesans\OAuth2\Client\OAuth2ClientOptions;

abstract class OAuth2ClientTestCase extends TestCase
{
    /**
     * @param array<string, mixed> $overrides
     */
    protected function options(array $overrides = []): OAuth2ClientOptions
    {
        $value = static function (string $key, mixed $default) use ($overrides): mixed {
            return array_key_exists($key, $overrides) ? $overrides[$key] : $default;
        };

        return new OAuth2ClientOptions(
            clientId: $this->stringValue($value('clientId', 'client-id')),
            clientSecret: $this->nullableStringValue($value('clientSecret', 'client-secret')),
            redirectUri: $this->nullableStringValue($value('redirectUri', 'https://app.example.com/callback')),
            authorizationEndpoint: $this->stringValue($value('authorizationEndpoint', 'https://idp.example.com/authorize')),
            tokenEndpoint: $this->stringValue($value('tokenEndpoint', 'https://idp.example.com/token')),
            revocationEndpoint: $this->nullableStringValue($value('revocationEndpoint', null)),
            introspectionEndpoint: $this->nullableStringValue($value('introspectionEndpoint', null)),
            scopes: $this->stringListValue($value('scopes', ['openid', 'profile'])),
            tokenEndpointAuthMethod: $this->nullableStringValue($value('tokenEndpointAuthMethod', null)),
            defaultHeaders: $this->stringMapValue($value('defaultHeaders', [])),
            leeway: $this->intValue($value('leeway', 30)),
            clock: $value('clock', null) instanceof \Closure ? $value('clock', null) : null,
            allowInsecureHttp: $value('allowInsecureHttp', false) === true,
            allowUnsafeRedirectingClient: $value('allowUnsafeRedirectingClient', false) === true,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function jsonResponse(int $status, array $data): Response
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json'],
            json_encode($data, JSON_THROW_ON_ERROR),
        );
    }

    protected function errorResponse(int $status, string $error, ?string $description = null): Response
    {
        $data = ['error' => $error];
        if ($description !== null) {
            $data['error_description'] = $description;
        }

        return $this->jsonResponse($status, $data);
    }

    protected function emptyResponse(int $status = 200): Response
    {
        return new Response($status);
    }

    private function stringValue(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private function nullableStringValue(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * @return list<string>
     */
    private function stringListValue(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $result[] = $item;
            }
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    private function stringMapValue(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && is_string($item)) {
                $result[$key] = $item;
            }
        }

        return $result;
    }

    private function intValue(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }
}
