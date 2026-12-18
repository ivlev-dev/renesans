<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Dpop;

use JsonException;
use Renesans\Jwt\Base64Url;

final class DpopKeyThumbprint
{
    private const PRIVATE_MEMBERS = ['d', 'k', 'p', 'q', 'dp', 'dq', 'qi', 'oth'];

    /**
     * @param array<array-key, mixed> $jwk
     */
    public static function fromJwk(array $jwk): string
    {
        foreach (self::PRIVATE_MEMBERS as $member) {
            if (array_key_exists($member, $jwk)) {
                throw new DpopException(sprintf('DPoP JWK must not contain private member "%s"', $member));
            }
        }

        $kty = $jwk['kty'] ?? null;

        if (!is_string($kty) || $kty === '') {
            throw new DpopException('DPoP JWK is missing "kty"');
        }

        $required = match ($kty) {
            'RSA' => ['e', 'kty', 'n'],
            'EC' => ['crv', 'kty', 'x', 'y'],
            'OKP' => ['crv', 'kty', 'x'],
            default => throw new DpopException(sprintf('Unsupported DPoP JWK key type: %s', $kty)),
        };

        /** @var array<string, string> $members */
        $members = [];
        $safe = true;

        foreach ($required as $name) {
            $value = $jwk[$name] ?? null;

            if (!is_string($value) || $value === '') {
                throw new DpopException(sprintf('DPoP JWK member "%s" must be a non-empty string', $name));
            }

            $members[$name] = $value;

            if ($safe && strspn($value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-') !== strlen($value)) {
                $safe = false;
            }
        }

        if ($safe) {
            $json = '{"' . $required[0] . '":"' . $members[$required[0]] . '"';

            for ($index = 1, $count = count($required); $index < $count; $index++) {
                $name = $required[$index];
                $json .= ',"' . $name . '":"' . $members[$name] . '"';
            }

            $json .= '}';
        } else {
            ksort($members);

            try {
                $json = json_encode($members, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } catch (JsonException $exception) {
                throw new DpopException('Unable to encode DPoP JWK thumbprint input', 'invalid_dpop_proof', 400, [], $exception);
            }
        }

        return Base64Url::encode(hash('sha256', $json, true));
    }

    public static function isValid(string $thumbprint): bool
    {
        return strlen($thumbprint) === 43
            && strspn($thumbprint, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-') === 43;
    }

    public static function accessTokenHash(\Renesans\Jwt\Algorithm $algorithm, string $accessToken): string
    {
        $digest = hash($algorithm->hashAlgorithm(), $accessToken, true);

        return Base64Url::encode(substr($digest, 0, intdiv(strlen($digest), 2)));
    }
}
