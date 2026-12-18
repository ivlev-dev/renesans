<?php

declare(strict_types=1);

namespace Renesans\Oidc\Provider;

use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Base64Url;
use Renesans\Oidc\Exception\InvalidConfigurationException;
use Renesans\Oidc\Exception\InvalidIdTokenException;

class IdTokenIssuer
{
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
        $claims = $extraClaims;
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

        return $this->options->idTokenManager->issue(
            $claims,
            algorithm: $this->options->signingAlgorithm,
        );
    }

    private function tokenHash(Algorithm $algorithm, string $value): string
    {
        $digest = hash($algorithm->hashAlgorithm(), $value, true);
        $leftHalf = substr($digest, 0, intdiv(strlen($digest), 2));

        return Base64Url::encode($leftHalf);
    }
}
