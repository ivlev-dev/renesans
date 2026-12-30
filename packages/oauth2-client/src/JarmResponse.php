<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

use JsonException;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Exception\JwtException;
use Renesans\Jwt\Key\DerSignature;
use Renesans\Jwt\Key\EcKey;
use Renesans\Jwt\Key\EdDsaKey;
use Renesans\Jwt\Key\KeyInterface;
use Renesans\Jwt\Key\KeySet;
use Renesans\Jwt\Key\RsaKey;
use Renesans\OAuth2\Client\Exception\OAuth2ClientException;
use SodiumException;

final readonly class JarmResponse
{
    /**
     * @param array<string, mixed> $claims
     */
    public function __construct(
        public array $claims,
        public ?string $code,
        public ?string $state,
        public ?string $error,
        public ?string $errorDescription,
    ) {
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public static function extractResponseParameter(array $parameters): string
    {
        $response = $parameters['response'] ?? null;

        if (!is_string($response) || trim($response) === '') {
            throw new OAuth2ClientException('Authorization response is missing the response parameter');
        }

        return $response;
    }

    public static function verify(
        string $jwt,
        KeySet $keys,
        string $issuer,
        string $clientId,
        int $now,
        int $leeway = 30,
    ): self {
        if (trim($jwt) === '') {
            throw new OAuth2ClientException('JARM response must not be empty');
        }

        if (trim($issuer) === '' || trim($clientId) === '') {
            throw new OAuth2ClientException('Issuer and client_id are required to verify JARM responses');
        }

        $parts = explode('.', $jwt);

        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            throw new OAuth2ClientException('JARM response validation failed: Token must contain exactly three segments');
        }

        try {
            $header = self::decodeJsonObject(Base64Url::decode($parts[0]), 'header');
            $claims = self::decodeJsonObject(Base64Url::decode($parts[1]), 'payload');
            $signature = Base64Url::decode($parts[2]);
        } catch (JwtException|JsonException $exception) {
            throw new OAuth2ClientException('JARM response validation failed: ' . $exception->getMessage(), 0, $exception);
        }

        $typ = $header['typ'] ?? null;

        if (!is_string($typ) || strcasecmp($typ, 'oauth-authz-resp+jwt') !== 0) {
            throw new OAuth2ClientException('JARM response validation failed: Token header "typ" must be "oauth-authz-resp+jwt"');
        }

        $algorithm = self::resolveAlgorithm($header);
        $key = self::resolveKey($header, $algorithm, $keys);

        try {
            $valid = self::verifySignature($key, $algorithm, $parts[0] . '.' . $parts[1], $signature);
        } catch (JwtException $exception) {
            throw new OAuth2ClientException('JARM response validation failed: ' . $exception->getMessage(), 0, $exception);
        }

        if (!$valid) {
            throw new OAuth2ClientException('JARM response validation failed: Invalid token signature');
        }

        self::validateClaims($claims, $issuer, $clientId, $now, $leeway);

        $claimCode = $claims['code'] ?? null;
        $claimError = $claims['error'] ?? null;
        $claimState = $claims['state'] ?? null;
        $claimErrorDescription = $claims['error_description'] ?? null;

        return new self(
            $claims,
            is_string($claimCode) ? $claimCode : null,
            is_string($claimState) ? $claimState : null,
            is_string($claimError) ? $claimError : null,
            is_string($claimErrorDescription) ? $claimErrorDescription : null,
        );
    }

    /**
     * @param array<string, mixed> $header
     */
    private static function resolveAlgorithm(array $header): Algorithm
    {
        $headerAlg = $header['alg'] ?? null;

        if (!is_string($headerAlg) || $headerAlg === '') {
            throw new OAuth2ClientException('JARM response validation failed: Token header is missing "alg"');
        }

        $algorithm = Algorithm::tryFrom($headerAlg);

        if ($algorithm === null) {
            throw new OAuth2ClientException('JARM response validation failed: Unsupported token algorithm: ' . $headerAlg);
        }

        if ($algorithm->isHmac() || !$algorithm->isAsymmetric()) {
            throw new OAuth2ClientException('JARM response algorithm must be asymmetric');
        }

        return $algorithm;
    }

    /**
     * @param array<string, mixed> $header
     */
    private static function resolveKey(array $header, Algorithm $algorithm, KeySet $keys): KeyInterface
    {
        $kid = null;

        if (array_key_exists('kid', $header) && $header['kid'] !== null) {
            if (!is_string($header['kid'])) {
                throw new OAuth2ClientException('JARM response validation failed: Token header "kid" must be a string');
            }

            $kid = $header['kid'];
        }

        try {
            $key = $keys->resolve($kid, $algorithm->value);
        } catch (JwtException $exception) {
            throw new OAuth2ClientException('JARM response validation failed: ' . $exception->getMessage(), 0, $exception);
        }

        if (!$key->supportsAlgorithm($algorithm)) {
            throw new OAuth2ClientException('JARM response validation failed: Key is not compatible with algorithm ' . $algorithm->value);
        }

        return $key;
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function validateClaims(
        array $claims,
        string $issuer,
        string $clientId,
        int $now,
        int $leeway,
    ): void {
        if (array_key_exists('sub', $claims) && !is_string($claims['sub'])) {
            throw new OAuth2ClientException('JARM response validation failed: Claim "sub" must be a string');
        }

        if (array_key_exists('jti', $claims) && !is_string($claims['jti'])) {
            throw new OAuth2ClientException('JARM response validation failed: Claim "jti" must be a string');
        }

        $claimIssuer = $claims['iss'] ?? null;

        if (!is_string($claimIssuer) || rtrim($claimIssuer, '/') !== rtrim($issuer, '/')) {
            throw new OAuth2ClientException('JARM response issuer does not match');
        }

        self::validateAudience($claims, $clientId);
        self::validateTimeClaims($claims, $now, $leeway);
        self::validatePayloadClaims($claims);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function validateAudience(array $claims, string $clientId): void
    {
        $audience = $claims['aud'] ?? null;

        if (is_string($audience)) {
            $audiences = [$audience];
        } elseif (is_array($audience) && array_is_list($audience)) {
            $audiences = [];

            foreach ($audience as $item) {
                if (!is_string($item) || $item === '') {
                    throw new OAuth2ClientException('JARM response audience must contain strings');
                }

                $audiences[] = $item;
            }
        } else {
            throw new OAuth2ClientException('JARM response is missing audience');
        }

        if (!in_array($clientId, $audiences, true)) {
            throw new OAuth2ClientException('JARM response audience does not include this client');
        }
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function validateTimeClaims(array $claims, int $now, int $leeway): void
    {
        $expiration = $claims['exp'] ?? null;

        if (!is_int($expiration)) {
            throw new OAuth2ClientException('JARM response is missing exp claim');
        }

        if ($expiration <= $now - $leeway) {
            throw new OAuth2ClientException('JARM response has expired');
        }

        if (array_key_exists('iat', $claims)) {
            $issuedAt = $claims['iat'];

            if (!is_int($issuedAt)) {
                throw new OAuth2ClientException('JARM response iat must be an integer');
            }

            if ($issuedAt > $now + $leeway) {
                throw new OAuth2ClientException('JARM response was issued in the future');
            }
        }

        if (array_key_exists('nbf', $claims)) {
            $notBefore = $claims['nbf'];

            if (!is_int($notBefore)) {
                throw new OAuth2ClientException('JARM response nbf must be an integer');
            }

            if ($notBefore > $now + $leeway) {
                throw new OAuth2ClientException('JARM response is not valid yet');
            }
        }
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function validatePayloadClaims(array $claims): void
    {
        $error = $claims['error'] ?? null;

        if ($error !== null && (!is_string($error) || $error === '')) {
            throw new OAuth2ClientException('JARM response error must be a non-empty string');
        }

        $errorDescription = $claims['error_description'] ?? null;

        if ($errorDescription !== null && !is_string($errorDescription)) {
            throw new OAuth2ClientException('JARM response error_description must be a string');
        }

        $code = $claims['code'] ?? null;

        if ($code !== null && (!is_string($code) || $code === '')) {
            throw new OAuth2ClientException('JARM response code must be a non-empty string');
        }

        if ($error !== null && $code !== null) {
            throw new OAuth2ClientException('JARM response must not contain both code and error');
        }

        if ($error === null && $code === null) {
            throw new OAuth2ClientException('JARM response is missing code');
        }

        $state = $claims['state'] ?? null;

        if ($state !== null && !is_string($state)) {
            throw new OAuth2ClientException('JARM response state must be a string');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeJsonObject(string $json, string $label): array
    {
        $offset = strspn($json, " \t\n\r\0\x0B");

        if (!isset($json[$offset]) || $json[$offset] !== '{') {
            throw new OAuth2ClientException(sprintf('JARM response validation failed: Token %s must be a JSON object', $label));
        }

        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        if (!is_array($decoded)) {
            throw new OAuth2ClientException(sprintf('JARM response validation failed: Token %s must be a JSON object', $label));
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private static function verifySignature(KeyInterface $key, Algorithm $algorithm, string $input, string $signature): bool
    {
        if ($algorithm->isRsa()) {
            if (!$key instanceof RsaKey) {
                throw new OAuth2ClientException('JARM response validation failed: RSA algorithm requires an RSA key');
            }

            $opensslAlgorithm = $algorithm->opensslAlgorithm();

            if ($opensslAlgorithm === null) {
                throw new OAuth2ClientException('JARM response validation failed: Unsupported RSA algorithm');
            }

            return openssl_verify($input, $signature, $key->publicKey(), $opensslAlgorithm) === 1;
        }

        if ($algorithm->isEcdsa()) {
            if (!$key instanceof EcKey) {
                throw new OAuth2ClientException('JARM response validation failed: ECDSA algorithm requires an EC key');
            }

            $opensslAlgorithm = $algorithm->opensslAlgorithm();
            $partLength = $algorithm->ecdsaPartLength();

            if ($opensslAlgorithm === null || $partLength === null) {
                throw new OAuth2ClientException('JARM response validation failed: Unsupported ECDSA algorithm');
            }

            if (strlen($signature) !== $partLength * 2) {
                return false;
            }

            return openssl_verify(
                $input,
                DerSignature::rawToDer($signature, $partLength),
                $key->publicKey(),
                $opensslAlgorithm,
            ) === 1;
        }

        if ($algorithm->isEdDsa()) {
            if (!$key instanceof EdDsaKey) {
                throw new OAuth2ClientException('JARM response validation failed: EdDSA algorithm requires an Ed25519 key');
            }

            if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
                return false;
            }

            $publicKey = $key->publicKey();

            if ($publicKey === '') {
                return false;
            }

            try {
                return sodium_crypto_sign_verify_detached($signature, $input, $publicKey);
            } catch (SodiumException) {
                return false;
            }
        }

        throw new OAuth2ClientException('JARM response validation failed: Unsupported algorithm');
    }
}
