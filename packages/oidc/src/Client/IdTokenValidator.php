<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use Closure;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Exception\KeyNotFoundException;
use Renesans\Jwt\Exception\JwtException;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\JwtValidationOptions;
use Renesans\Jwt\Key\KeySet;
use Renesans\Oidc\Exception\InvalidIdTokenException;
use Throwable;

final class IdTokenValidator
{
    private readonly ?Closure $clock;

    private readonly JwtValidationOptions $validationOptions;

    private ?KeySet $cachedKeySet = null;

    private ?JwtManager $cachedManager = null;

    private ?string $cachedHeaderSegment = null;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $cachedHeader = null;

    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        private readonly OidcOptions $options,
        private readonly JwksProviderInterface $jwks,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock;
        $this->validationOptions = new JwtValidationOptions(
            leeway: $this->options->leewaySeconds,
            validateIat: false,
        );
    }

    public function validate(
        string $idToken,
        ProviderMetadata $metadata,
        ?string $expectedNonce = null,
        ?string $accessToken = null,
        ?string $code = null,
        ?int $maxAge = null,
    ): OidcClaims {
        $header = $this->parseHeader($idToken);
        $algorithm = $this->resolveAlgorithm($header, $metadata);
        $jwt = $this->validateSignature($idToken, $metadata, $algorithm);
        $claims = $jwt->getClaims();

        $this->validateClaims($claims, $algorithm, $expectedNonce, $accessToken, $code, $maxAge);

        return new OidcClaims($claims);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseHeader(string $idToken): array
    {
        $first = strpos($idToken, '.');
        $length = strlen($idToken);

        if ($first === false || $first === 0) {
            throw new InvalidIdTokenException('ID token must contain exactly three segments');
        }

        $second = strpos($idToken, '.', $first + 1);

        if (
            $second === false
            || $second === $first + 1
            || $second === $length - 1
            || strpos($idToken, '.', $second + 1) !== false
        ) {
            throw new InvalidIdTokenException('ID token must contain exactly three segments');
        }

        $headerSegment = substr($idToken, 0, $first);

        if ($headerSegment === $this->cachedHeaderSegment && $this->cachedHeader !== null) {
            return $this->cachedHeader;
        }

        try {
            $json = Base64Url::decode($headerSegment);
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            throw new InvalidIdTokenException('ID token header is invalid', 0, $exception);
        }

        if (!is_array($decoded)) {
            throw new InvalidIdTokenException('ID token header must be a JSON object');
        }

        foreach ($decoded as $key => $_) {
            if (!is_string($key)) {
                throw new InvalidIdTokenException('ID token header must be a JSON object');
            }
        }

        $this->cachedHeaderSegment = $headerSegment;
        $this->cachedHeader = $decoded;

        return $decoded;
    }

    /**
     * @param array<string, mixed> $header
     */
    private function resolveAlgorithm(array $header, ProviderMetadata $metadata): Algorithm
    {
        $algValue = $header['alg'] ?? null;

        if (!is_string($algValue) || $algValue === '') {
            throw new InvalidIdTokenException('ID token header is missing "alg"');
        }

        if (strtolower($algValue) === 'none') {
            throw new InvalidIdTokenException('ID token algorithm "none" is not allowed');
        }

        $algorithm = Algorithm::tryFrom($algValue);

        if ($algorithm === null) {
            throw new InvalidIdTokenException(sprintf('Unsupported ID token algorithm: %s', $algValue));
        }

        if ($algorithm->isHmac()) {
            throw new InvalidIdTokenException('HMAC algorithms are not allowed for ID tokens with public JWKS');
        }

        if (!$metadata->supportsSigningAlgorithm($algValue)) {
            throw new InvalidIdTokenException(sprintf('ID token algorithm %s is not supported by the provider metadata', $algValue));
        }

        return $algorithm;
    }

    private function validateSignature(string $idToken, ProviderMetadata $metadata, Algorithm $algorithm): \Renesans\Jwt\Jwt
    {
        try {
            return $this->validateWithKeys($idToken, $metadata, $algorithm, false);
        } catch (KeyNotFoundException) {
            try {
                return $this->validateWithKeys($idToken, $metadata, $algorithm, true);
            } catch (JwtException $exception) {
                throw new InvalidIdTokenException('ID token validation failed: ' . $exception->getMessage(), 0, $exception);
            }
        } catch (JwtException $exception) {
            throw new InvalidIdTokenException('ID token validation failed: ' . $exception->getMessage(), 0, $exception);
        }
    }

    private function validateWithKeys(string $idToken, ProviderMetadata $metadata, Algorithm $algorithm, bool $forceRefresh): \Renesans\Jwt\Jwt
    {
        $keys = $this->jwks->getKeys($metadata->jwksUri, $forceRefresh);

        if ($this->cachedManager === null || $this->cachedKeySet !== $keys) {
            $jwtOptions = new JwtOptions(
                leeway: $this->options->leewaySeconds,
                typ: 'JWT',
                clock: $this->clock,
            );
            $this->cachedManager = new JwtManager($keys, $jwtOptions);
            $this->cachedKeySet = $keys;
        }

        return $this->cachedManager->validate($idToken, $this->validationOptions);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function validateClaims(
        array $claims,
        Algorithm $algorithm,
        ?string $expectedNonce,
        ?string $accessToken,
        ?string $code,
        ?int $maxAge,
    ): void {
        $now = $this->now();
        $leeway = $this->options->leewaySeconds;

        $issuer = $claims['iss'] ?? null;

        if (!is_string($issuer) || $issuer === '') {
            throw new InvalidIdTokenException('ID token is missing "iss" claim');
        }

        if (rtrim($issuer, '/') !== $this->options->issuer) {
            throw new InvalidIdTokenException('ID token issuer does not match the expected issuer');
        }

        $subject = $claims['sub'] ?? null;

        if (!is_string($subject) || trim($subject) === '') {
            throw new InvalidIdTokenException('ID token is missing "sub" claim');
        }

        $audience = $claims['aud'] ?? null;

        if (is_string($audience)) {
            $audiences = [$audience];
        } elseif (is_array($audience) && array_is_list($audience)) {
            $audiences = [];

            foreach ($audience as $item) {
                if (!is_string($item) || $item === '') {
                    throw new InvalidIdTokenException('ID token "aud" claim must contain only non-empty strings');
                }

                $audiences[] = $item;
            }
        } else {
            throw new InvalidIdTokenException('ID token "aud" claim must be a string or a list of strings');
        }

        if ($audiences === [] || !in_array($this->options->clientId, $audiences, true)) {
            throw new InvalidIdTokenException('ID token audience does not include this client');
        }

        $authorizedParty = $claims['azp'] ?? null;

        if (array_key_exists('azp', $claims)) {
            if (!is_string($authorizedParty) || $authorizedParty !== $this->options->clientId) {
                throw new InvalidIdTokenException('ID token "azp" claim does not match this client');
            }
        } elseif (count($audiences) > 1) {
            throw new InvalidIdTokenException('ID token with multiple audiences requires "azp" claim');
        }

        $expiration = $claims['exp'] ?? null;

        if (!is_int($expiration)) {
            throw new InvalidIdTokenException('ID token is missing a valid "exp" claim');
        }

        if ($expiration <= $now - $leeway) {
            throw new InvalidIdTokenException('ID token has expired');
        }

        $issuedAt = $claims['iat'] ?? null;

        if (!is_int($issuedAt)) {
            throw new InvalidIdTokenException('ID token is missing a valid "iat" claim');
        }

        if ($issuedAt > $now + $leeway) {
            throw new InvalidIdTokenException('ID token was issued in the future');
        }

        if (array_key_exists('nbf', $claims)) {
            $notBefore = $claims['nbf'];

            if (!is_int($notBefore)) {
                throw new InvalidIdTokenException('ID token "nbf" claim must be an integer');
            }

            if ($notBefore > $now + $leeway) {
                throw new InvalidIdTokenException('ID token is not valid yet');
            }
        }

        if ($expectedNonce !== null) {
            $nonce = $claims['nonce'] ?? null;

            if (!is_string($nonce) || !hash_equals($expectedNonce, $nonce)) {
                throw new InvalidIdTokenException('ID token nonce does not match');
            }
        } elseif (array_key_exists('nonce', $claims) && !is_string($claims['nonce'])) {
            throw new InvalidIdTokenException('ID token "nonce" claim must be a string');
        }

        $authTime = $claims['auth_time'] ?? null;

        if (array_key_exists('auth_time', $claims) && !is_int($authTime)) {
            throw new InvalidIdTokenException('ID token "auth_time" claim must be an integer');
        }

        if ($maxAge !== null) {
            if (!is_int($authTime)) {
                throw new InvalidIdTokenException('ID token is missing "auth_time" claim required by max_age');
            }

            if ($authTime > $now + $leeway) {
                throw new InvalidIdTokenException('ID token "auth_time" is in the future');
            }

            if ($authTime + $maxAge + $leeway < $now) {
                throw new InvalidIdTokenException('User authentication is older than max_age');
            }
        }

        $this->validateTokenHash($claims, 'at_hash', $accessToken, $algorithm, 'access token');
        $this->validateTokenHash($claims, 'c_hash', $code, $algorithm, 'authorization code');
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function validateTokenHash(
        array $claims,
        string $claimName,
        ?string $token,
        Algorithm $algorithm,
        string $label,
    ): void {
        if (!array_key_exists($claimName, $claims)) {
            return;
        }

        $claim = $claims[$claimName];

        if (!is_string($claim) || $claim === '') {
            throw new InvalidIdTokenException(sprintf('ID token "%s" claim must be a non-empty string', $claimName));
        }

        if ($token === null || $token === '') {
            throw new InvalidIdTokenException(sprintf('Cannot verify "%s" without the %s', $claimName, $label));
        }

        $digest = hash($algorithm->hashAlgorithm(), $token, true);
        $leftHalf = substr($digest, 0, intdiv(strlen($digest), 2));
        $expected = Base64Url::encode($leftHalf);

        if (!hash_equals($expected, $claim)) {
            throw new InvalidIdTokenException(sprintf('ID token "%s" does not match the %s', $claimName, $label));
        }
    }

    private function now(): int
    {
        if ($this->clock === null) {
            return time();
        }

        return ($this->clock)();
    }
}
