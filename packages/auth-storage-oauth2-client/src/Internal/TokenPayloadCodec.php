<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\OAuth2\Client\Internal;

use Closure;
use InvalidArgumentException;
use JsonException;
use Renesans\OAuth2\Client\Exception\OAuth2ClientException;
use Renesans\OAuth2\Client\OAuth2Token;
use Throwable;

final class TokenPayloadCodec
{
    private const int FORMAT_VERSION = 2;

    /**
     * @var (Closure(string, string): string)|null
     */
    private readonly ?Closure $encrypt;

    /**
     * @var (Closure(string, string): string)|null
     */
    private readonly ?Closure $decrypt;

    /**
     * @param (callable(string, string): string)|null $encrypt
     * @param (callable(string, string): string)|null $decrypt
     */
    public function __construct(?callable $encrypt = null, ?callable $decrypt = null, bool $allowPlaintext = false)
    {
        if (($encrypt === null) !== ($decrypt === null)) {
            throw new InvalidArgumentException(
                'OAuth2 token encryption requires both encrypt and decrypt callbacks or neither.',
            );
        }

        if ($encrypt === null && !$allowPlaintext) {
            throw new InvalidArgumentException(
                'OAuth2 token encryption is not configured; pass encrypt and decrypt callbacks backed by an application key, or explicitly opt in to legacy plaintext storage with allowPlaintext: true.',
            );
        }

        $this->encrypt = $encrypt === null ? null : Closure::fromCallable($encrypt);
        $this->decrypt = $decrypt === null ? null : Closure::fromCallable($decrypt);
    }

    public function encode(OAuth2Token $token, string $key): string
    {
        try {
            $json = self::encodeJson([
                'access_token' => $token->accessToken,
                'token_type' => $token->tokenType,
                'refresh_token' => $token->refreshToken,
                'expires_at' => $token->expiresAt,
                'scopes' => $token->scopes,
                'raw_response' => $token->rawResponse,
            ]);
        } catch (InvalidArgumentException $error) {
            throw new OAuth2ClientException('Unable to encode OAuth2 token', 0, $error);
        }

        if ($this->encrypt === null) {
            return $json;
        }

        try {
            $ciphertext = ($this->encrypt)($json, self::aad($key));
        } catch (Throwable $error) {
            throw new OAuth2ClientException('Unable to encrypt OAuth2 token', 0, $error);
        }

        if ($ciphertext === '') {
            throw new OAuth2ClientException('Unable to encrypt OAuth2 token');
        }

        try {
            return self::encodeJson([
                'version' => self::FORMAT_VERSION,
                'ciphertext' => $ciphertext,
            ]);
        } catch (InvalidArgumentException $error) {
            throw new OAuth2ClientException('Unable to encode OAuth2 token', 0, $error);
        }
    }

    public function decode(string $payload, string $key): ?OAuth2Token
    {
        try {
            $decoded = self::decodeJson($payload);
        } catch (InvalidArgumentException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        if (array_key_exists('version', $decoded) || array_key_exists('ciphertext', $decoded)) {
            $decoded = $this->openEnvelope($decoded, $key);

            if ($decoded === null) {
                return null;
            }
        }

        return self::hydrate($decoded);
    }

    /**
     * @param array<array-key, mixed> $decoded
     * @return array<array-key, mixed>|null
     */
    private function openEnvelope(array $decoded, string $key): ?array
    {
        $version = $decoded['version'] ?? null;
        $ciphertext = $decoded['ciphertext'] ?? null;

        if ($version !== self::FORMAT_VERSION || !is_string($ciphertext) || $ciphertext === '' || count($decoded) !== 2) {
            return null;
        }

        if ($this->decrypt === null) {
            throw new OAuth2ClientException('OAuth2 token payload is encrypted but decryption is not configured');
        }

        try {
            $plaintext = ($this->decrypt)($ciphertext, self::aad($key));
        } catch (Throwable $error) {
            throw new OAuth2ClientException('Unable to decrypt OAuth2 token', 0, $error);
        }

        if ($plaintext === '') {
            return null;
        }

        try {
            $inner = self::decodeJson($plaintext);
        } catch (InvalidArgumentException) {
            return null;
        }

        if (!is_array($inner)) {
            return null;
        }

        return $inner;
    }

    /**
     * @param array<array-key, mixed> $decoded
     */
    private static function hydrate(array $decoded): ?OAuth2Token
    {
        $accessToken = $decoded['access_token'] ?? null;
        $tokenType = $decoded['token_type'] ?? null;
        $refreshToken = $decoded['refresh_token'] ?? null;
        $expiresAt = $decoded['expires_at'] ?? null;
        $scopes = $decoded['scopes'] ?? null;
        $rawResponse = $decoded['raw_response'] ?? null;

        if (!is_string($accessToken) || trim($accessToken) === '') {
            return null;
        }

        if (!is_string($tokenType) || $tokenType === '') {
            return null;
        }

        if ($refreshToken !== null && !is_string($refreshToken)) {
            return null;
        }

        if ($expiresAt !== null && !is_int($expiresAt)) {
            return null;
        }

        if (!is_array($scopes) || !array_is_list($scopes)) {
            return null;
        }

        foreach ($scopes as $scope) {
            if (!is_string($scope)) {
                return null;
            }
        }

        if ($rawResponse !== null) {
            if (!is_array($rawResponse) || (array_is_list($rawResponse) && $rawResponse !== [])) {
                return null;
            }

            foreach ($rawResponse as $name => $_) {
                if (!is_string($name)) {
                    return null;
                }
            }
        }

        /** @var list<string> $scopes */
        /** @var array<string, mixed>|null $rawResponse */
        try {
            return new OAuth2Token(
                $accessToken,
                $tokenType,
                $refreshToken,
                $expiresAt,
                $scopes,
                $rawResponse,
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private static function aad(string $key): string
    {
        return 'renesans:oauth2-client:token:v' . self::FORMAT_VERSION . ':' . $key;
    }

    private static function encodeJson(mixed $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $error) {
            throw new InvalidArgumentException('Unable to encode auth storage JSON payload.', 0, $error);
        }
    }

    private static function decodeJson(mixed $value): mixed
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('Stored auth storage JSON value is invalid.');
        }

        try {
            return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new InvalidArgumentException('Stored auth storage JSON value is invalid.', 0, $error);
        }
    }
}
