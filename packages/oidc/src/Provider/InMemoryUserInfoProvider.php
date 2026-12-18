<?php

declare(strict_types=1);

namespace Renesans\Oidc\Provider;

use InvalidArgumentException;

final class InMemoryUserInfoProvider implements UserInfoProviderInterface
{
    /**
     * @param array<string, array<string, mixed>> $users
     */
    public function __construct(
        private array $users = [],
    ) {
        foreach ($users as $subject => $claims) {
            if ($subject === '') {
                throw new InvalidArgumentException('User subject must not be empty');
            }
        }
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
        $claims['sub'] = $subject;

        return $claims;
    }
}
