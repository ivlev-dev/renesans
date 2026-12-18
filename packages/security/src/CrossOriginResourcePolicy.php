<?php

declare(strict_types=1);

namespace Renesans\Security;

enum CrossOriginResourcePolicy: string
{
    case SameOrigin = 'same-origin';
    case SameSite = 'same-site';
    case CrossOrigin = 'cross-origin';

    public static function normalize(self|string $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        $normalized = strtolower(trim($value));

        foreach (self::cases() as $case) {
            if ($case->value === $normalized) {
                return $case;
            }
        }

        throw new InvalidSecurityHeaderException('Invalid Cross-Origin-Resource-Policy value.');
    }
}
