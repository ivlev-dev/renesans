<?php

declare(strict_types=1);

namespace Renesans\Oidc\Provider;

interface UserInfoProviderInterface
{
    /**
     * @param list<string> $scopes
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function getClaims(string $subject, array $scopes, array $context = []): array;
}
