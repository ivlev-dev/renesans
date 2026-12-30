<?php

declare(strict_types=1);

namespace Renesans\Jwt;

use JsonException;
use Renesans\Jwt\Exception\ExpiredTokenException;
use Renesans\Jwt\Exception\InvalidClaimException;
use Renesans\Jwt\Exception\InvalidTokenException;
use Renesans\Jwt\Exception\JwtException;
use Renesans\Jwt\Exception\KeyNotFoundException;
use Renesans\Jwt\Exception\RevokedTokenException;
use Renesans\Jwt\Exception\SignatureException;
use Renesans\Jwt\Exception\UnsupportedAlgorithmException;
use Renesans\Jwt\Key\DerSignature;
use Renesans\Jwt\Key\EcKey;
use Renesans\Jwt\Key\EdDsaKey;
use Renesans\Jwt\Key\HmacKey;
use Renesans\Jwt\Key\KeyInterface;
use Renesans\Jwt\Key\KeyResolverInterface;
use Renesans\Jwt\Key\KeySet;
use Renesans\Jwt\Key\RsaKey;
use SodiumException;

final class JwtManager
{
    private readonly KeyResolverInterface $keys;

    private ?string $issueHeaderKey = null;

    private ?string $issueHeaderSegment = null;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $cachedHeader = null;

    private ?string $cachedHeaderSegment = null;

    private ?string $cachedPayloadSegment = null;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $cachedClaims = null;

    public function __construct(
        KeyInterface|KeyResolverInterface $keys,
        private readonly JwtOptions $options = new JwtOptions(),
        private readonly ?JwtRevocationInterface $revocation = null,
    ) {
        $this->keys = $keys instanceof KeyResolverInterface ? $keys : new KeySet([$keys]);
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function issue(array $claims, ?string $kid = null, ?string $algorithm = null, ?string $typ = null): string
    {
        $alg = $this->resolveAlgorithm($algorithm);

        $key = $this->keys->resolve($kid, $alg->value);

        if (!$key->supportsAlgorithm($alg)) {
            throw new KeyNotFoundException(sprintf('Key is not compatible with algorithm %s', $alg->value));
        }

        $headerKid = $key->kid() ?? $kid;
        $typ ??= $this->options->typ;
        $headerKey = $alg->value . "\0" . ($headerKid ?? '') . "\0" . ($typ ?? '');

        if ($headerKey === $this->issueHeaderKey && $this->issueHeaderSegment !== null) {
            $headerSegment = $this->issueHeaderSegment;
        } else {
            $header = ['alg' => $alg->value];

            if ($typ !== null && $typ !== '') {
                $header['typ'] = $typ;
            }

            if ($headerKid !== null && $headerKid !== '') {
                $header['kid'] = $headerKid;
            }

            $headerSegment = Base64Url::encode($this->encodeObject($header));
            $this->issueHeaderKey = $headerKey;
            $this->issueHeaderSegment = $headerSegment;
        }

        $payload = $claims;

        if (!array_key_exists('iat', $payload)) {
            $payload['iat'] = $this->options->now();
        }

        $payloadSegment = Base64Url::encode($this->encodeObject($payload));
        $signingInput = $headerSegment . '.' . $payloadSegment;
        $signature = $this->sign($key, $alg, $signingInput);

        return $signingInput . '.' . Base64Url::encode($signature);
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function encode(array $claims, ?string $kid = null, ?string $algorithm = null, ?string $typ = null): string
    {
        return $this->issue($claims, $kid, $algorithm, $typ);
    }

    public function validate(string $token, ?JwtValidationOptions $options = null): Jwt
    {
        $parsed = $this->parse($token);
        $header = $parsed['header'];
        $claims = $parsed['claims'];
        $signature = $parsed['signature'];

        $algValue = $header['alg'] ?? null;

        if (!is_string($algValue) || $algValue === '') {
            throw new InvalidTokenException('Token header is missing "alg"');
        }

        $alg = Algorithm::tryFrom($algValue);

        if ($alg === null) {
            throw new UnsupportedAlgorithmException(sprintf('Unsupported token algorithm: %s', $algValue));
        }

        $expectedAlgorithm = $this->options->algorithm;

        if ($expectedAlgorithm !== null && $alg !== $expectedAlgorithm) {
            throw new UnsupportedAlgorithmException(sprintf(
                'Token algorithm %s is not allowed; expected %s',
                $alg->value,
                $expectedAlgorithm->value,
            ));
        }

        if (array_key_exists('typ', $header) && $header['typ'] !== null && !is_string($header['typ'])) {
            throw new InvalidTokenException('Token header "typ" must be a string');
        }

        if (array_key_exists('crit', $header)) {
            $crit = $header['crit'];

            if (!is_array($crit) || $crit === [] || !array_is_list($crit)) {
                throw new InvalidTokenException('Token header "crit" must be a non-empty list of strings');
            }

            foreach ($crit as $criticalHeader) {
                if (!is_string($criticalHeader) || $criticalHeader === '') {
                    throw new InvalidTokenException('Token header "crit" must contain only non-empty strings');
                }
            }

            throw new InvalidTokenException('Unsupported token critical header extension');
        }

        $expectedTyp = $this->options->typ;

        if ($expectedTyp !== null && $expectedTyp !== '') {
            $typ = $header['typ'] ?? null;

            if (!is_string($typ) || $typ === '') {
                throw new InvalidTokenException('Token header is missing "typ"');
            }

            if (strcasecmp($typ, $expectedTyp) !== 0) {
                throw new InvalidTokenException(sprintf(
                    'Token header "typ" is not allowed; expected %s',
                    $expectedTyp,
                ));
            }
        }

        if (array_key_exists('kid', $header) && $header['kid'] !== null) {
            if (!is_string($header['kid'])) {
                throw new InvalidTokenException('Token header "kid" must be a string');
            }

            $kid = $header['kid'];
        } else {
            $kid = null;
        }

        $key = $this->keys->resolve($kid, $algValue);

        if (!$key->supportsAlgorithm($alg)) {
            throw new KeyNotFoundException(sprintf('Key is not compatible with algorithm %s', $alg->value));
        }

        $signingInput = $parsed['signingInput'];

        if (!$this->verify($key, $alg, $signingInput, $signature)) {
            throw new SignatureException('Invalid token signature');
        }

        $jwt = new Jwt($header, $claims, $signature, $token);
        $this->validateClaims($jwt, $options);

        if ($this->revocation !== null && $this->revocation->isRevoked($jwt)) {
            throw new RevokedTokenException('Token has been revoked');
        }

        return $jwt;
    }

    /**
     * Parses a token without verifying its signature or claims.
     *
     * @deprecated Debug-only API. Never use the result for authorization or any security decision;
     *             use validate() instead.
     */
    public function decodeUnverified(string $token): Jwt
    {
        $parsed = $this->parse($token);

        return new Jwt($parsed['header'], $parsed['claims'], $parsed['signature'], $token);
    }

    public function revoke(Jwt $jwt, ?int $ttl = null): void
    {
        if ($this->revocation === null) {
            throw new JwtException('Token revocation is not configured');
        }

        $this->revocation->revoke($jwt, $ttl);
    }

    private function resolveAlgorithm(?string $algorithm): Algorithm
    {
        if ($algorithm === null) {
            return $this->options->algorithm ?? Algorithm::HS256;
        }

        $resolved = Algorithm::tryFrom($algorithm);

        if ($resolved === null) {
            throw new UnsupportedAlgorithmException(sprintf('Unsupported algorithm: %s', $algorithm));
        }

        return $resolved;
    }

    /**
     * @return array{
     *     header: array<string, mixed>,
     *     claims: array<string, mixed>,
     *     signature: string,
     *     signingInput: string
     * }
     */
    private function parse(string $token): array
    {
        if (strlen($token) > $this->options->maxTokenLength) {
            throw new InvalidTokenException('Token exceeds the maximum allowed length');
        }

        $parts = explode('.', $token);

        if (count($parts) !== 3) {
            throw new InvalidTokenException('Token must contain exactly three segments');
        }

        [$headerSegment, $payloadSegment, $signatureSegment] = $parts;

        if ($headerSegment === '' || $payloadSegment === '' || $signatureSegment === '') {
            throw new InvalidTokenException('Token segments must not be empty');
        }

        if ($this->cachedHeaderSegment === $headerSegment && $this->cachedHeader !== null) {
            $header = $this->cachedHeader;
        } else {
            $header = $this->decodeJsonObject(Base64Url::decode($headerSegment), 'header');
            $this->cachedHeaderSegment = $headerSegment;
            $this->cachedHeader = $header;
        }

        $signature = Base64Url::decode($signatureSegment);

        if ($this->cachedPayloadSegment === $payloadSegment && $this->cachedClaims !== null) {
            $claims = $this->cachedClaims;
        } else {
            $claims = $this->decodeJsonObject(Base64Url::decode($payloadSegment), 'payload');
            $this->cachedPayloadSegment = $payloadSegment;
            $this->cachedClaims = $claims;
        }

        return [
            'header' => $header,
            'claims' => $claims,
            'signature' => $signature,
            'signingInput' => $headerSegment . '.' . $payloadSegment,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonObject(string $json, string $label): array
    {
        $offset = strspn($json, " \t\n\r\0\x0B");

        if (!isset($json[$offset]) || $json[$offset] !== '{') {
            throw new InvalidTokenException(sprintf('Token %s must be a JSON object', $label));
        }

        if ($this->containsDuplicateKeys($json)) {
            throw new InvalidTokenException(sprintf('Token %s contains duplicate JSON member names', $label));
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidTokenException(sprintf('Invalid JSON in token %s', $label), 0, $exception);
        }

        if (!is_array($decoded)) {
            throw new InvalidTokenException(sprintf('Token %s must be a JSON object', $label));
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }


    private function containsDuplicateKeys(string $json): bool
    {
        $length = strlen($json);
        $offset = strspn($json, " \t\n\r\0\x0B");

        if ($offset >= $length || $json[$offset] !== '{') {
            return false;
        }

        $offset++;
        $seen = [];

        while (true) {
            $offset += strspn($json, " \t\n\r\0\x0B", $offset);

            if ($offset >= $length) {
                return false;
            }

            if ($json[$offset] === '}') {
                return false;
            }

            if ($json[$offset] !== '"') {
                return false;
            }

            $keyEnd = self::skipJsonString($json, $offset);

            if ($keyEnd === null) {
                return false;
            }

            $rawKey = substr($json, $offset, $keyEnd - $offset);
            $offset = $keyEnd;

            try {
                $key = json_decode($rawKey, true, 1, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return false;
            }

            if (!is_string($key)) {
                return false;
            }

            if (isset($seen[$key])) {
                return true;
            }

            $seen[$key] = true;
            $offset += strspn($json, " \t\n\r\0\x0B", $offset);

            if ($offset >= $length || $json[$offset] !== ':') {
                return false;
            }

            $offset++;
            $offset = self::skipJsonValue($json, $offset);

            if ($offset < 0) {
                return false;
            }

            $offset += strspn($json, " \t\n\r\0\x0B", $offset);

            if ($offset >= $length) {
                return false;
            }

            if ($json[$offset] === ',') {
                $offset++;

                continue;
            }

            return false;
        }
    }

    private static function skipJsonString(string $json, int $offset): ?int
    {
        $length = strlen($json);

        if ($offset >= $length || $json[$offset] !== '"') {
            return null;
        }

        $offset++;

        while ($offset < $length) {
            $character = $json[$offset];

            if ($character === '"') {
                return $offset + 1;
            }

            if ($character === '\\') {
                $offset += 2;

                continue;
            }

            $offset++;
        }

        return null;
    }

    private static function skipJsonValue(string $json, int $offset): int
    {
        $length = strlen($json);
        $offset += strspn($json, " \t\n\r\0\x0B", $offset);

        if ($offset >= $length) {
            return -1;
        }

        $character = $json[$offset];

        if ($character === '"') {
            $end = self::skipJsonString($json, $offset);

            return $end ?? -1;
        }

        if ($character === '{' || $character === '[') {
            $stack = [$character === '{' ? '}' : ']'];
            $offset++;

            while ($offset < $length && $stack !== []) {
                $character = $json[$offset];

                if ($character === '"') {
                    $end = self::skipJsonString($json, $offset);

                    if ($end === null) {
                        return -1;
                    }

                    $offset = $end;

                    continue;
                }

                if ($character === '{') {
                    $stack[] = '}';
                } elseif ($character === '[') {
                    $stack[] = ']';
                } elseif ($character === '}' || $character === ']') {
                    if (array_pop($stack) !== $character) {
                        return -1;
                    }
                }

                $offset++;
            }

            return $stack === [] ? $offset : -1;
        }

        while ($offset < $length) {
            $character = $json[$offset];

            if ($character === ',' || $character === '}' || $character === ']' || $character === ' ' || $character === "\t" || $character === "\n" || $character === "\r") {
                break;
            }

            $offset++;
        }

        return $offset;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function encodeObject(array $data): string
    {
        if ($data === []) {
            return '{}';
        }

        try {
            $json = json_encode(
                $data,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException $exception) {
            throw new InvalidClaimException('Unable to encode token JSON', 0, $exception);
        }

        return $json;
    }

    private function sign(KeyInterface $key, Algorithm $algorithm, string $input): string
    {
        if ($algorithm->isHmac()) {
            if (!$key instanceof HmacKey) {
                throw new SignatureException('HMAC algorithm requires an HMAC key');
            }

            return hash_hmac($algorithm->hashAlgorithm(), $input, $key->secret(), true);
        }

        if ($algorithm->isRsa()) {
            if (!$key instanceof RsaKey) {
                throw new SignatureException('RSA algorithm requires an RSA key');
            }

            $privateKey = $key->privateKey();

            if ($privateKey === null) {
                throw new SignatureException('RSA key has no private part');
            }

            $opensslAlgorithm = $algorithm->opensslAlgorithm();

            if ($opensslAlgorithm === null) {
                throw new UnsupportedAlgorithmException(sprintf('Unsupported RSA algorithm: %s', $algorithm->value));
            }

            $signature = '';

            if (!openssl_sign($input, $signature, $privateKey, $opensslAlgorithm)) {
                throw new SignatureException('Unable to create RSA signature');
            }

            return $signature;
        }

        if ($algorithm->isEcdsa()) {
            if (!$key instanceof EcKey) {
                throw new SignatureException('ECDSA algorithm requires an EC key');
            }

            $privateKey = $key->privateKey();

            if ($privateKey === null) {
                throw new SignatureException('EC key has no private part');
            }

            $opensslAlgorithm = $algorithm->opensslAlgorithm();
            $partLength = $algorithm->ecdsaPartLength();

            if ($opensslAlgorithm === null || $partLength === null) {
                throw new UnsupportedAlgorithmException(sprintf('Unsupported ECDSA algorithm: %s', $algorithm->value));
            }

            $derSignature = '';

            if (!openssl_sign($input, $derSignature, $privateKey, $opensslAlgorithm)) {
                throw new SignatureException('Unable to create ECDSA signature');
            }

            return DerSignature::derToRaw($derSignature, $partLength);
        }

        if ($algorithm->isEdDsa()) {
            if (!$key instanceof EdDsaKey) {
                throw new SignatureException('EdDSA algorithm requires an Ed25519 key');
            }

            $secretKey = $key->secretKey();

            if ($secretKey === null || $secretKey === '') {
                throw new SignatureException('Ed25519 key has no private part');
            }

            try {
                return sodium_crypto_sign_detached($input, $secretKey);
            } catch (SodiumException $exception) {
                throw new SignatureException('Unable to create Ed25519 signature', 0, $exception);
            }
        }

        throw new UnsupportedAlgorithmException(sprintf('Unsupported algorithm: %s', $algorithm->value));
    }

    private function verify(KeyInterface $key, Algorithm $algorithm, string $input, string $signature): bool
    {
        if ($algorithm->isHmac()) {
            if (!$key instanceof HmacKey) {
                throw new SignatureException('HMAC algorithm requires an HMAC key');
            }

            $expected = hash_hmac($algorithm->hashAlgorithm(), $input, $key->secret(), true);

            return hash_equals($expected, $signature);
        }

        if ($algorithm->isRsa()) {
            if (!$key instanceof RsaKey) {
                throw new SignatureException('RSA algorithm requires an RSA key');
            }

            $opensslAlgorithm = $algorithm->opensslAlgorithm();

            if ($opensslAlgorithm === null) {
                throw new UnsupportedAlgorithmException(sprintf('Unsupported RSA algorithm: %s', $algorithm->value));
            }

            return openssl_verify($input, $signature, $key->publicKey(), $opensslAlgorithm) === 1;
        }

        if ($algorithm->isEcdsa()) {
            if (!$key instanceof EcKey) {
                throw new SignatureException('ECDSA algorithm requires an EC key');
            }

            $opensslAlgorithm = $algorithm->opensslAlgorithm();
            $partLength = $algorithm->ecdsaPartLength();

            if ($opensslAlgorithm === null || $partLength === null) {
                throw new UnsupportedAlgorithmException(sprintf('Unsupported ECDSA algorithm: %s', $algorithm->value));
            }

            if (strlen($signature) !== $partLength * 2) {
                return false;
            }

            $derSignature = DerSignature::rawToDer($signature, $partLength);

            return openssl_verify($input, $derSignature, $key->publicKey(), $opensslAlgorithm) === 1;
        }

        if ($algorithm->isEdDsa()) {
            if (!$key instanceof EdDsaKey) {
                throw new SignatureException('EdDSA algorithm requires an Ed25519 key');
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

        throw new UnsupportedAlgorithmException(sprintf('Unsupported algorithm: %s', $algorithm->value));
    }

    private function validateClaims(Jwt $jwt, ?JwtValidationOptions $validation): void
    {
        $claims = $jwt->getClaims();
        $leeway = $validation !== null ? ($validation->leeway ?? $this->options->leeway) : $this->options->leeway;
        $now = $this->options->now();
        $validateIat = $validation !== null ? ($validation->validateIat ?? true) : true;

        if (array_key_exists('sub', $claims) && !is_string($claims['sub'])) {
            throw new InvalidClaimException('Claim "sub" must be a string');
        }

        if (array_key_exists('jti', $claims) && !is_string($claims['jti'])) {
            throw new InvalidClaimException('Claim "jti" must be a string');
        }

        if (array_key_exists('iss', $claims) && !is_string($claims['iss'])) {
            throw new InvalidClaimException('Claim "iss" must be a string');
        }

        $hasAudience = array_key_exists('aud', $claims);
        $tokenAudience = $hasAudience ? $this->normalizeAudience($claims['aud']) : null;
        $requireExpiration = $validation !== null
            ? ($validation->requireExpiration ?? $this->options->requireExpiration)
            : $this->options->requireExpiration;

        if ($requireExpiration && !array_key_exists('exp', $claims)) {
            throw new InvalidClaimException('Claim "exp" is required');
        }

        if (array_key_exists('exp', $claims)) {
            $exp = $claims['exp'];

            if (!is_int($exp)) {
                throw new InvalidClaimException('Claim "exp" must be an integer');
            }

            if ($exp <= $now - $leeway) {
                throw new ExpiredTokenException('Token has expired');
            }
        }

        if (array_key_exists('nbf', $claims)) {
            $nbf = $claims['nbf'];

            if (!is_int($nbf)) {
                throw new InvalidClaimException('Claim "nbf" must be an integer');
            }

            if ($nbf > $now + $leeway) {
                throw new InvalidClaimException('Token is not valid yet');
            }
        }

        if ($validateIat && array_key_exists('iat', $claims)) {
            $iat = $claims['iat'];

            if (!is_int($iat)) {
                throw new InvalidClaimException('Claim "iat" must be an integer');
            }

            if ($iat > $now + $leeway) {
                throw new InvalidClaimException('Token was issued in the future');
            }
        }

        $expectedIssuer = $validation !== null ? $validation->issuer ?? $this->options->issuer : $this->options->issuer;

        if ($expectedIssuer !== null) {
            $issuer = $claims['iss'] ?? null;

            if (!is_string($issuer)) {
                throw new InvalidClaimException('Claim "iss" is missing or must be a string');
            }

            if (is_string($expectedIssuer)) {
                if ($issuer !== $expectedIssuer) {
                    throw new InvalidClaimException('Token issuer is not allowed');
                }
            } else {
                $expectedIssuers = $this->normalizeExpectedList($expectedIssuer, 'issuer');

                if (!in_array($issuer, $expectedIssuers, true)) {
                    throw new InvalidClaimException('Token issuer is not allowed');
                }
            }
        }

        $expectedAudience = $validation !== null ? $validation->audience ?? $this->options->audience : $this->options->audience;

        if ($expectedAudience !== null) {
            if (!$hasAudience) {
                throw new InvalidClaimException('Token audience is missing');
            }

            if (is_string($expectedAudience)) {
                if (!in_array($expectedAudience, $tokenAudience, true)) {
                    throw new InvalidClaimException('Token audience is not allowed');
                }
            } else {
                $expectedAudiences = $this->normalizeExpectedList($expectedAudience, 'audience');
                $matched = false;

                foreach ($tokenAudience as $audience) {
                    if (in_array($audience, $expectedAudiences, true)) {
                        $matched = true;
                        break;
                    }
                }

                if (!$matched) {
                    throw new InvalidClaimException('Token audience is not allowed');
                }
            }
        }

        $requiredClaims = $validation !== null ? $validation->requiredClaims ?? $this->options->requiredClaims : $this->options->requiredClaims;

        foreach ($requiredClaims as $claim) {
            if (!array_key_exists($claim, $claims)) {
                throw new InvalidClaimException(sprintf('Missing required claim: %s', $claim));
            }
        }
    }

    /**
     * @return list<string>
     */
    private function normalizeAudience(mixed $value): array
    {
        if (is_string($value)) {
            return [$value];
        }

        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidClaimException('Claim "aud" must be a string or a list of strings');
        }

        $result = [];

        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new InvalidClaimException('Claim "aud" must contain only strings');
            }

            $result[] = $item;
        }

        return $result;
    }

    /**
     * @param string|array<array-key, mixed> $value
     * @return list<string>
     */
    private function normalizeExpectedList(string|array $value, string $name): array
    {
        if (is_string($value)) {
            return [$value];
        }

        $result = [];

        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new JwtException(sprintf('Expected %s list must contain only strings', $name));
            }

            $result[] = $item;
        }

        return $result;
    }
}
