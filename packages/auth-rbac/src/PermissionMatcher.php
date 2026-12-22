<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac;

final class PermissionMatcher
{
    /**
     * Matches a required permission against a granted permission pattern.
     *
     * Supports the global wildcard "*" and partial "*" wildcards such as
     * "posts.*" or "posts.*.read".
     */
    public static function matches(string $granted, string $required): bool
    {
        if ($granted === '' || $required === '') {
            return false;
        }

        if ($granted === $required || $granted === '*') {
            return true;
        }

        if (!str_contains($granted, '*')) {
            return false;
        }

        $pattern = str_replace('\\*', '.*', preg_quote($granted, '/'));

        return preg_match('/\A' . $pattern . '\z/', $required) === 1;
    }

    /**
     * Legacy exact matching with only the global "*" wildcard.
     */
    public static function matchesLegacy(string $granted, string $required): bool
    {
        if ($granted === '' || $required === '') {
            return false;
        }

        return $granted === $required || $granted === '*';
    }
}
