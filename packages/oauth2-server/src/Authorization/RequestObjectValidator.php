<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Authorization;

use JsonException;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Exception\JwtException;
use Renesans\Jwt\Key\JwkSet;
use Renesans\Jwt\Key\KeySet;
use Renesans\OAuth2\Server\Dpop\DpopReplayStoreInterface;
use Renesans\OAuth2\Server\Exception\InvalidRequestException;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Support\AsymmetricSignature;

final class RequestObjectValidator
{
    private const ALLOWED_ALGORITHMS = ['ES256', 'ES384', 'ES512', 'RS256', 'RS384', 'RS512', 'EdDSA'];

    private const KEY_CACHE_LIMIT = 64;

    /**
     * @var array<string, KeySet>
     */
    private static array $keySets = [];

    private const PARAMETER_NAMES = [
        'response_type',
        'client_id',
        'redirect_uri',
        'scope',
        'state',
        'nonce',
        'code_challenge',
        'code_challenge_method',
        'prompt',
        'response_mode',
        'dpop_jkt',
        'max_age',
        'acr_values',
        'login_hint',
    ];

    /**
     * @return array<string, string>
     */
    public static function validate(
        string $requestObject,
        Client $client,
        ?string $issuer,
        string $authorizationEndpoint,
        int $now,
        int $leeway = 300,
        ?DpopReplayStoreInterface $replayStore = null,
    ): array {
        if ($requestObject === '' || strpbrk($requestObject, " \t\r\n\f\v") !== false) {
            throw new InvalidRequestException('Invalid request object');
        }

        $parts = explode('.', $requestObject);

        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            throw new InvalidRequestException('Invalid request object');
        }

        try {
            $headerJson = Base64Url::decode($parts[0]);
            $header = json_decode($headerJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JwtException|JsonException $exception) {
            throw new InvalidRequestException('Invalid request object header', 400);
        }

        if (!is_array($header) || array_is_list($header)) {
            throw new InvalidRequestException('Invalid request object header');
        }

        foreach ($header as $name => $_) {
            if (!is_string($name)) {
                throw new InvalidRequestException('Invalid request object header');
            }
        }

        $typ = $header['typ'] ?? null;

        if ($typ !== null && (!is_string($typ) || !in_array(strtolower($typ), ['oauth-authz-req+jwt', 'jwt'], true))) {
            throw new InvalidRequestException('Invalid request object typ');
        }

        $algName = $header['alg'] ?? null;

        if (!is_string($algName) || !in_array($algName, self::ALLOWED_ALGORITHMS, true)) {
            throw new InvalidRequestException('Unsupported request object algorithm');
        }

        $algorithm = Algorithm::from($algName);

        if ($algorithm->isHmac() || !$algorithm->isAsymmetric()) {
            throw new InvalidRequestException('Request object algorithm must be asymmetric');
        }

        if ($client->jwks === []) {
            throw new InvalidRequestException('Client has no request object signing keys');
        }

        $keySet = self::resolveKeySet($client->jwks);

        try {
            $claimsJson = Base64Url::decode($parts[1]);
            $claims = json_decode($claimsJson, true, 512, JSON_THROW_ON_ERROR);
            $signature = Base64Url::decode($parts[2]);
        } catch (JwtException|JsonException $exception) {
            throw new InvalidRequestException('Request object validation failed: ' . $exception->getMessage(), 400);
        }

        if (!is_array($claims)) {
            throw new InvalidRequestException('Request object validation failed: Invalid JSON in token payload', 400);
        }

        try {
            $kid = null;

            if (array_key_exists('kid', $header) && $header['kid'] !== null) {
                if (!is_string($header['kid'])) {
                    throw new InvalidRequestException('Request object validation failed: Token header "kid" must be a string', 400);
                }

                $kid = $header['kid'];
            }

            $key = $keySet->resolve($kid, $algName);

            if (!$key->supportsAlgorithm($algorithm)) {
                throw new InvalidRequestException('Request object validation failed: Key is not compatible with algorithm ' . $algorithm->value, 400);
            }

            $valid = AsymmetricSignature::verify($key, $algorithm, $parts[0] . '.' . $parts[1], $signature);
        } catch (JwtException $exception) {
            throw new InvalidRequestException('Request object validation failed: ' . $exception->getMessage(), 400);
        }

        if (!$valid) {
            throw new InvalidRequestException('Request object validation failed: Invalid token signature', 400);
        }

        if (array_key_exists('sub', $claims) && !is_string($claims['sub'])) {
            throw new InvalidRequestException('Request object validation failed: Claim "sub" must be a string', 400);
        }

        $claimIssuer = $claims['iss'] ?? null;

        if (!is_string($claimIssuer) || $claimIssuer !== $client->clientId) {
            throw new InvalidRequestException('Request object issuer does not match client_id');
        }

        $claimClientId = $claims['client_id'] ?? null;

        if (!is_string($claimClientId) || $claimClientId !== $client->clientId) {
            throw new InvalidRequestException('Request object client_id does not match the authenticated client');
        }

        $audience = $claims['aud'] ?? null;

        if (is_string($audience)) {
            $audiences = [$audience];
        } elseif (is_array($audience) && array_is_list($audience)) {
            $audiences = [];

            foreach ($audience as $item) {
                if (!is_string($item) || $item === '') {
                    throw new InvalidRequestException('Request object audience must contain strings');
                }

                $audiences[] = $item;
            }
        } else {
            throw new InvalidRequestException('Request object is missing a valid audience');
        }

        $expectedAudiences = [rtrim($authorizationEndpoint, '/')];
        if ($issuer !== null && $issuer !== '') {
            $expectedAudiences[] = rtrim($issuer, '/');
        }

        $audienceMatched = false;

        foreach ($audiences as $candidate) {
            if (in_array(rtrim($candidate, '/'), $expectedAudiences, true)) {
                $audienceMatched = true;
                break;
            }
        }

        if (!$audienceMatched) {
            throw new InvalidRequestException('Request object audience is not the authorization server');
        }

        $expiration = $claims['exp'] ?? null;

        if (!is_int($expiration)) {
            throw new InvalidRequestException('Request object is missing a valid "exp" claim');
        }

        if ($expiration <= $now - $leeway) {
            throw new InvalidRequestException('Request object has expired');
        }

        if (array_key_exists('iat', $claims)) {
            $issuedAt = $claims['iat'];

            if (!is_int($issuedAt)) {
                throw new InvalidRequestException('Request object "iat" must be an integer');
            }

            if ($issuedAt > $now + $leeway) {
                throw new InvalidRequestException('Request object was issued in the future');
            }
        }

        if (array_key_exists('nbf', $claims)) {
            $notBefore = $claims['nbf'];

            if (!is_int($notBefore)) {
                throw new InvalidRequestException('Request object "nbf" must be an integer');
            }

            if ($notBefore > $now + $leeway) {
                throw new InvalidRequestException('Request object is not valid yet');
            }
        }

        if (array_key_exists('request', $claims) || array_key_exists('request_uri', $claims)) {
            throw new InvalidRequestException('Request object must not contain request or request_uri');
        }

        $jti = $claims['jti'] ?? null;

        if ($jti !== null) {
            if (!is_string($jti) || trim($jti) === '') {
                throw new InvalidRequestException('Request object "jti" must be a non-empty string');
            }

            if ($replayStore !== null) {
                $replayKey = 'jar:' . $client->clientId . ':' . $jti;

                if (!$replayStore->consume($replayKey, max($now, $expiration) + $leeway)) {
                    throw new InvalidRequestException('Request object has already been used');
                }
            }
        }

        $params = [];

        foreach (self::PARAMETER_NAMES as $name) {
            if (!array_key_exists($name, $claims)) {
                continue;
            }

            $value = $claims[$name];

            if (is_string($value)) {
                $params[$name] = $value;
            } elseif ($name === 'max_age' && is_int($value)) {
                $params[$name] = (string) $value;
            } else {
                throw new InvalidRequestException(sprintf('Request object parameter "%s" must be a string', $name));
            }
        }

        if (!isset($params['response_type']) || $params['response_type'] === '') {
            throw new InvalidRequestException('Request object is missing response_type');
        }

        if (!isset($params['redirect_uri']) || $params['redirect_uri'] === '') {
            throw new InvalidRequestException('Request object is missing redirect_uri');
        }

        return $params;
    }

    /**
     * @param array<array-key, mixed> $clientJwks
     */
    private static function resolveKeySet(array $clientJwks): KeySet
    {
        $jwks = array_key_exists('keys', $clientJwks) ? $clientJwks : ['keys' => $clientJwks];
        $fingerprint = hash('sha256', serialize($jwks));
        $cached = self::$keySets[$fingerprint] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        try {
            $keys = JwkSet::fromArray($jwks)->toKeySet();
        } catch (JwtException $exception) {
            throw new InvalidRequestException('Request object validation failed: ' . $exception->getMessage(), 400);
        }

        if (count(self::$keySets) >= self::KEY_CACHE_LIMIT) {
            $oldest = array_key_first(self::$keySets);
            unset(self::$keySets[$oldest]);
        }

        self::$keySets[$fingerprint] = $keys;

        return $keys;
    }
}
