<?php

declare(strict_types=1);

namespace Renesans\Security;

enum CrossOriginOpenerPolicy: string
{
    case SameOrigin = 'same-origin';
    case SameOriginAllowPopups = 'same-origin-allow-popups';
    case UnsafeNone = 'unsafe-none';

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

        throw new InvalidSecurityHeaderException('Invalid Cross-Origin-Opener-Policy value.');
    }
}
