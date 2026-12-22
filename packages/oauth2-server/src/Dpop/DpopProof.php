<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Dpop;

use JsonException;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Exception\JwtException;
use Renesans\Jwt\Key\JwkSet;
use Renesans\Jwt\Key\KeyInterface;
use Renesans\OAuth2\Server\Support\AsymmetricSignature;

final readonly class DpopProof
{
    public const ALLOWED_ALGORITHMS = ['ES256', 'ES384', 'ES512', 'RS256', 'RS384', 'RS512', 'EdDSA'];

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $claims
     * @param array<string, mixed> $jwk
     */
    public function __construct(
        public string $jkt,
        public string $jti,
        public string $htm,
        public string $htu,
        public int $iat,
        public Algorithm $algorithm,
        public array $jwk,
        public array $header,
        public array $claims,
        public ?string $nonce = null,
    ) {
    }

    public static function verify(
        string $proof,
        string $method,
        string $url,
        int $now,
        int $leeway = 300,
        ?string $accessToken = null,
        ?string $expectedJkt = null,
        ?string $expectedNonce = null,
    ): self {
        [$parts, $header, $claims] = self::parseProof($proof);
        [$algorithm, $jkt, $key, $jwk] = self::resolveKeyMaterial($parts[0], $header);

        if ($expectedJkt !== null && !hash_equals($expectedJkt, $jkt)) {
            throw new DpopException('DPoP proof key does not match the expected key');
        }

        self::verifySignature($key, $algorithm, $parts[0] . '.' . $parts[1], $parts[2]);
        self::validateStandardClaims($claims, $now, $leeway);
        $required = self::validateRequiredClaims($claims, $method, $url, $now, $leeway, $accessToken, $expectedNonce, $algorithm);

        return new self(
            jkt: $jkt,
            jti: $required['jti'],
            htm: $required['htm'],
            htu: $required['htu'],
            iat: $required['iat'],
            algorithm: $algorithm,
            jwk: $jwk,
            header: $header,
            claims: $claims,
            nonce: $required['nonce'],
        );
    }

    /**
     * @return array{
     *     0: array{0: string, 1: string, 2: string},
     *     1: array<string, mixed>,
     *     2: array<string, mixed>
     * }
     */
    private static function parseProof(string $proof): array
    {
        if ($proof === '' || strpbrk($proof, " \t\r\n\f\v") !== false) {
            throw new DpopException('DPoP proof must be a compact JWT without whitespace');
        }

        $parts = explode('.', $proof);

        if (count($parts) !== 3) {
            throw new DpopException('DPoP proof must contain exactly three segments');
        }

        if ($parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            throw new DpopException('DPoP proof segments must not be empty');
        }

        $decoded = self::decodeParts($parts[0], $parts[1]);

        /** @var array{0: string, 1: string, 2: string} $parts */
        return [$parts, $decoded[0], $decoded[1]];
    }

    /**
     * @param array<string, mixed> $header
     * @return array{0: Algorithm, 1: string, 2: KeyInterface, 3: array<string, mixed>}
     */
    private static function resolveKeyMaterial(string $headerSegment, array $header): array
    {
        $cached = DpopProofMaterialCache::get($headerSegment);

        if ($cached !== null) {
            return [$cached['algorithm'], $cached['jkt'], $cached['key'], $cached['jwk']];
        }

        $typ = $header['typ'] ?? null;

        if (!is_string($typ) || strtolower($typ) !== 'dpop+jwt') {
            throw new DpopException('DPoP proof header "typ" must be "dpop+jwt"');
        }

        $algName = $header['alg'] ?? null;

        if (!is_string($algName) || !in_array($algName, self::ALLOWED_ALGORITHMS, true)) {
            throw new DpopException('DPoP proof uses an unsupported algorithm');
        }

        $algorithm = Algorithm::from($algName);

        if ($algorithm->isHmac() || !$algorithm->isAsymmetric()) {
            throw new DpopException('DPoP proof algorithm must be asymmetric');
        }

        $jwk = $header['jwk'] ?? null;

        if (!is_array($jwk) || $jwk === [] || array_is_list($jwk)) {
            throw new DpopException('DPoP proof header must contain a public JWK');
        }

        foreach ($jwk as $name => $_) {
            if (!is_string($name)) {
                throw new DpopException('DPoP proof JWK members must be strings');
            }
        }

        /** @var array<string, mixed> $jwk */
        $jkt = DpopKeyThumbprint::fromJwk($jwk);
        $keyJwk = $jwk;
        $headerKid = $header['kid'] ?? null;

        if ($headerKid !== null) {
            if (!is_string($headerKid) || $headerKid === '') {
                throw new DpopException('DPoP proof header "kid" must be a string');
            }

            $keyJwk['kid'] = $headerKid;
        }

        try {
            $key = JwkSet::fromArray(['keys' => [$keyJwk]])->toKeySet()->resolve($headerKid, $algName);
        } catch (JwtException $exception) {
            throw new DpopException('DPoP proof signature or claims are invalid: ' . $exception->getMessage(), 'invalid_dpop_proof', 400, [], $exception);
        }

        DpopProofMaterialCache::put($headerSegment, [
            'algorithm' => $algorithm,
            'jkt' => $jkt,
            'key' => $key,
            'jwk' => $jwk,
        ]);

        return [$algorithm, $jkt, $key, $jwk];
    }

    private static function verifySignature(
        KeyInterface $key,
        Algorithm $algorithm,
        string $signingInput,
        string $signatureSegment,
    ): void {
        try {
            $signature = Base64Url::decode($signatureSegment);
            $valid = AsymmetricSignature::verify($key, $algorithm, $signingInput, $signature);
        } catch (JwtException $exception) {
            throw new DpopException('DPoP proof signature or claims are invalid: ' . $exception->getMessage(), 'invalid_dpop_proof', 400, [], $exception);
        }

        if (!$valid) {
            throw new DpopException('DPoP proof signature or claims are invalid: Invalid token signature', 'invalid_dpop_proof', 400);
        }
    }

    /**
     * @param array<string, mixed> $claims
     * @return array{jti: string, htm: string, htu: string, iat: int, nonce: ?string}
     */
    private static function validateRequiredClaims(
        array $claims,
        string $method,
        string $url,
        int $now,
        int $leeway,
        ?string $accessToken,
        ?string $expectedNonce,
        Algorithm $algorithm,
    ): array {
        $jti = $claims['jti'] ?? null;

        if (!is_string($jti) || trim($jti) === '' || strlen($jti) > 256) {
            throw new DpopException('DPoP proof is missing a valid "jti" claim');
        }

        $htm = $claims['htm'] ?? null;

        if (!is_string($htm) || $htm === '' || strtoupper($htm) !== strtoupper($method)) {
            throw new DpopException('DPoP proof "htm" does not match the HTTP method');
        }

        $htu = $claims['htu'] ?? null;

        if (!is_string($htu) || $htu === '' || str_contains($htu, '?') || str_contains($htu, '#')) {
            throw new DpopException('DPoP proof "htu" must not contain a query or fragment');
        }

        $expectedHtu = self::normalizeHtu($url);
        $actualHtu = self::normalizeHtu($htu);

        if ($expectedHtu === null || $actualHtu === null || !hash_equals($expectedHtu, $actualHtu)) {
            throw new DpopException('DPoP proof "htu" does not match the request URI');
        }

        $iat = $claims['iat'] ?? null;

        if (!is_int($iat)) {
            throw new DpopException('DPoP proof is missing a valid "iat" claim');
        }

        if ($iat > $now + $leeway || $iat < $now - $leeway) {
            throw new DpopException('DPoP proof "iat" is outside the accepted time window');
        }

        $nonce = self::validateNonce($claims, $expectedNonce);
        self::validateAccessTokenHash($claims, $accessToken, $algorithm);

        return [
            'jti' => $jti,
            'htm' => strtoupper($htm),
            'htu' => $actualHtu,
            'iat' => $iat,
            'nonce' => $nonce,
        ];
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function validateNonce(array $claims, ?string $expectedNonce): ?string
    {
        $nonce = $claims['nonce'] ?? null;

        if ($nonce !== null && !is_string($nonce)) {
            throw new DpopException('DPoP proof "nonce" must be a string');
        }

        if ($expectedNonce !== null) {
            if ($nonce === null || !hash_equals($expectedNonce, $nonce)) {
                throw new DpopException('DPoP proof nonce does not match');
            }
        }

        return $nonce;
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function validateAccessTokenHash(array $claims, ?string $accessToken, Algorithm $algorithm): void
    {
        $ath = $claims['ath'] ?? null;

        if ($ath !== null && !is_string($ath)) {
            throw new DpopException('DPoP proof "ath" must be a string');
        }

        if ($accessToken === null) {
            return;
        }

        if ($ath === null || $ath === '') {
            throw new DpopException('DPoP proof is missing the "ath" claim');
        }

        $expectedAth = DpopKeyThumbprint::accessTokenHash($algorithm, $accessToken);

        if (!hash_equals($expectedAth, $ath)) {
            throw new DpopException('DPoP proof "ath" does not match the access token');
        }
    }

    public static function normalizeHtu(string $url): ?string
    {
        if ($url === '' || strpbrk($url, " \t\r\n\f\v") !== false) {
            return null;
        }

        $parts = parse_url($url);

        if (!is_array($parts)) {
            return null;
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';

        if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;

        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = null;
        }

        $hostPart = str_contains($host, ':') ? '[' . trim($host, '[]') . ']' : $host;
        $path = isset($parts['path']) && $parts['path'] !== '' ? $parts['path'] : '/';

        return $scheme . '://' . $hostPart . ($port !== null ? ':' . $port : '') . $path;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function decodeParts(string $headerSegment, string $claimsSegment): array
    {
        try {
            $headerJson = Base64Url::decode($headerSegment);
            $claimsJson = Base64Url::decode($claimsSegment);
            $header = json_decode($headerJson, true, 512, JSON_THROW_ON_ERROR);
            $claims = json_decode($claimsJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JwtException|JsonException $exception) {
            throw new DpopException('DPoP proof is not a valid compact JWT', 'invalid_dpop_proof', 400, [], $exception);
        }

        if (!is_array($header) || !is_array($claims) || array_is_list($header) || array_is_list($claims)) {
            throw new DpopException('DPoP proof header and payload must be JSON objects');
        }

        foreach ($header as $name => $_) {
            if (!is_string($name)) {
                throw new DpopException('DPoP proof header members must be strings');
            }
        }

        foreach ($claims as $name => $_) {
            if (!is_string($name)) {
                throw new DpopException('DPoP proof claim names must be strings');
            }
        }

        /** @var array<string, mixed> $header */
        /** @var array<string, mixed> $claims */
        return [$header, $claims];
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function validateStandardClaims(array $claims, int $now, int $leeway): void
    {
        if (array_key_exists('sub', $claims) && !is_string($claims['sub'])) {
            throw new DpopException('DPoP proof signature or claims are invalid: Claim "sub" must be a string', 'invalid_dpop_proof', 400);
        }

        if (array_key_exists('jti', $claims) && !is_string($claims['jti'])) {
            throw new DpopException('DPoP proof signature or claims are invalid: Claim "jti" must be a string', 'invalid_dpop_proof', 400);
        }

        if (array_key_exists('iss', $claims) && !is_string($claims['iss'])) {
            throw new DpopException('DPoP proof signature or claims are invalid: Claim "iss" must be a string', 'invalid_dpop_proof', 400);
        }

        if (array_key_exists('aud', $claims)) {
            $audience = $claims['aud'];

            if (is_array($audience) && array_is_list($audience)) {
                foreach ($audience as $item) {
                    if (!is_string($item)) {
                        throw new DpopException('DPoP proof signature or claims are invalid: Claim "aud" must contain only strings', 'invalid_dpop_proof', 400);
                    }
                }
            } elseif (!is_string($audience)) {
                throw new DpopException('DPoP proof signature or claims are invalid: Claim "aud" must be a string or a list of strings', 'invalid_dpop_proof', 400);
            }
        }

        if (array_key_exists('exp', $claims)) {
            $expiration = $claims['exp'];

            if (!is_int($expiration)) {
                throw new DpopException('DPoP proof signature or claims are invalid: Claim "exp" must be an integer', 'invalid_dpop_proof', 400);
            }

            if ($expiration <= $now - $leeway) {
                throw new DpopException('DPoP proof signature or claims are invalid: Token has expired', 'invalid_dpop_proof', 400);
            }
        }

        if (array_key_exists('nbf', $claims)) {
            $notBefore = $claims['nbf'];

            if (!is_int($notBefore)) {
                throw new DpopException('DPoP proof signature or claims are invalid: Claim "nbf" must be an integer', 'invalid_dpop_proof', 400);
            }

            if ($notBefore > $now + $leeway) {
                throw new DpopException('DPoP proof signature or claims are invalid: Token is not valid yet', 'invalid_dpop_proof', 400);
            }
        }
    }
}
