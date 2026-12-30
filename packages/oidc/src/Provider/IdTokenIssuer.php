<?php

declare(strict_types=1);

namespace Renesans\Oidc\Provider;

use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Base64Url;
use Renesans\Oidc\Exception\InvalidConfigurationException;
use Renesans\Oidc\Exception\InvalidIdTokenException;

class IdTokenIssuer
{
    private const SCOPE_CLAIMS = [
        'profile' => ['name', 'family_name', 'given_name', 'middle_name', 'nickname', 'preferred_username', 'profile', 'picture', 'website', 'gender', 'birthdate', 'zoneinfo', 'locale', 'updated_at'],
        'email' => ['email', 'email_verified'],
        'phone' => ['phone_number', 'phone_number_verified'],
        'address' => ['address'],
    ];

    private ?Algorithm $algorithm = null;

    private ?string $algorithmName = null;

    public function __construct(
        private readonly OidcProviderOptions $options,
    ) {
    }

    /**
     * @param list<string> $scopes
     * @param array<string, mixed> $extraClaims
     */
    public function issue(
        string $subject,
        string $clientId,
        array $scopes,
        ?string $nonce = null,
        ?string $accessToken = null,
        ?int $authTime = null,
        array $extraClaims = [],
        ?string $code = null,
    ): string {
        if (trim($subject) === '') {
            throw new InvalidIdTokenException('ID token subject must not be empty');
        }

        if (trim($clientId) === '') {
            throw new InvalidIdTokenException('ID token audience must not be empty');
        }

        if ($this->algorithm === null || $this->algorithmName !== $this->options->signingAlgorithm) {
            $algorithm = Algorithm::tryFrom($this->options->signingAlgorithm);

            if ($algorithm === null) {
                throw new InvalidConfigurationException('Unsupported signing algorithm: ' . $this->options->signingAlgorithm);
            }

            $this->algorithm = $algorithm;
            $this->algorithmName = $this->options->signingAlgorithm;
        }

        $algorithm = $this->algorithm;

        $now = $this->options->now();
        $allowedClaims = $this->allowedScopeClaims($scopes);
        $claims = [];

        foreach ($extraClaims as $name => $value) {
            if ($this->isStandardClaim((string) $name) && !isset($allowedClaims[$name])) {
                continue;
            }

            $claims[$name] = $value;
        }
        $claims['iss'] = $this->options->issuer;
        $claims['sub'] = $subject;
        $claims['aud'] = $clientId;
        $claims['iat'] = $now;
        $claims['exp'] = $now + $this->options->idTokenTtl;
        $claims['auth_time'] = $authTime ?? $now;

        if ($nonce !== null && $nonce !== '') {
            $claims['nonce'] = $nonce;
        }

        if ($accessToken !== null && $accessToken !== '') {
            $claims['at_hash'] = $this->tokenHash($algorithm, $accessToken);
        }

        if ($code !== null && $code !== '') {
            $claims['c_hash'] = $this->tokenHash($algorithm, $code);
        }

        return $this->options->idTokenManager->issue(
            $claims,
            algorithm: $this->options->signingAlgorithm,
        );
    }

    /**
     * @param list<string> $scopes
     * @return array<string, true>
     */
    private function allowedScopeClaims(array $scopes): array
    {
        $allowed = [];

        foreach ($scopes as $scope) {
            foreach (self::SCOPE_CLAIMS[$scope] ?? [] as $claim) {
                $allowed[$claim] = true;
            }
        }

        return $allowed;
    }

    private function isStandardClaim(string $name): bool
    {
        foreach (self::SCOPE_CLAIMS as $claims) {
            if (in_array($name, $claims, true)) {
                return true;
            }
        }

        return false;
    }

    private function tokenHash(Algorithm $algorithm, string $value): string
    {
        $digest = hash($algorithm->hashAlgorithm(), $value, true);
        $leftHalf = substr($digest, 0, intdiv(strlen($digest), 2));

        return Base64Url::encode($leftHalf);
    }
}
