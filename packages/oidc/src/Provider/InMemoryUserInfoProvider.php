<?php

declare(strict_types=1);

namespace Renesans\Oidc\Provider;

use InvalidArgumentException;

final class InMemoryUserInfoProvider implements UserInfoProviderInterface
{
    /**
     * Standard OpenID Connect scope -> claim mappings (OIDC Core 5.4).
     *
     * @var array<string, list<string>>
     */
    private const DEFAULT_SCOPE_CLAIMS = [
        'profile' => [
            'name',
            'family_name',
            'given_name',
            'middle_name',
            'nickname',
            'preferred_username',
            'profile',
            'picture',
            'website',
            'gender',
            'birthdate',
            'zoneinfo',
            'locale',
            'updated_at',
        ],
        'email' => [
            'email',
            'email_verified',
        ],
        'phone' => [
            'phone_number',
            'phone_number_verified',
        ],
        'address' => [
            'address',
        ],
    ];

    /**
     * @var array<string, list<string>>
     */
    private readonly array $scopeClaims;

    /**
     * @param array<string, array<string, mixed>> $users
     * @param array<string, array<array-key, mixed>> $scopeClaims additional scope -> claims mappings
     */
    public function __construct(
        private array $users = [],
        array $scopeClaims = [],
    ) {
        foreach ($users as $subject => $claims) {
            if ($subject === '') {
                throw new InvalidArgumentException('User subject must not be empty');
            }
        }

        $merged = self::DEFAULT_SCOPE_CLAIMS;

        foreach ($scopeClaims as $scope => $claims) {
            if ($scope === '') {
                throw new InvalidArgumentException('Scope name must not be empty');
            }

            $normalized = [];

            foreach ($claims as $claim) {
                if (!is_string($claim) || $claim === '') {
                    throw new InvalidArgumentException('Scope claims must be non-empty strings');
                }

                $normalized[] = $claim;
            }

            $merged[$scope] = $normalized;
        }

        $this->scopeClaims = $merged;
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function addUser(string $subject, array $claims = []): void
    {
        if ($subject === '') {
            throw new InvalidArgumentException('User subject must not be empty');
        }

        $this->users[$subject] = $claims;
    }

    /**
     * @param list<string> $scopes
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function getClaims(string $subject, array $scopes, array $context = []): array
    {
        $claims = $this->users[$subject] ?? [];
        $allowed = ['sub' => true];

        foreach ($scopes as $scope) {
            foreach ($this->scopeClaims[$scope] ?? [] as $claim) {
                $allowed[$claim] = true;
            }
        }

        $result = [];

        foreach ($claims as $claim => $value) {
            if (isset($allowed[$claim])) {
                $result[$claim] = $value;
            }
        }

        $result['sub'] = $subject;

        return $result;
    }
}
