<?php

declare(strict_types=1);

namespace Renesans\Security;

enum FrameOption: string
{
    case Deny = 'DENY';
    case SameOrigin = 'SAMEORIGIN';

    public static function normalize(self|string $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        return match (strtoupper(trim($value))) {
            'DENY' => self::Deny,
            'SAMEORIGIN' => self::SameOrigin,
            default => throw new InvalidSecurityHeaderException('Invalid X-Frame-Options value.'),
        };
    }
}
