<?php

declare(strict_types=1);

namespace Renesans\Security;

enum ReferrerPolicy: string
{
    case NoReferrer = 'no-referrer';
    case NoReferrerWhenDowngrade = 'no-referrer-when-downgrade';
    case SameOrigin = 'same-origin';
    case Origin = 'origin';
    case StrictOrigin = 'strict-origin';
    case OriginWhenCrossOrigin = 'origin-when-cross-origin';
    case StrictOriginWhenCrossOrigin = 'strict-origin-when-cross-origin';
    case UnsafeUrl = 'unsafe-url';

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

        throw new InvalidSecurityHeaderException('Invalid Referrer-Policy value.');
    }
}
