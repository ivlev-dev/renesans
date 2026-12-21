<?php

declare(strict_types=1);

namespace Renesans\Jwt;

use InvalidArgumentException;

final readonly class JwtValidationOptions
{
    /**
     * @param string|list<string>|null $issuer
     * @param string|list<string>|null $audience
     * @param list<string>|null $requiredClaims
     */
    public function __construct(
        public ?int $leeway = null,
        public string|array|null $issuer = null,
        public string|array|null $audience = null,
        public ?array $requiredClaims = null,
        public ?bool $validateIat = null,
        public ?bool $requireExpiration = null,
    ) {
        if ($this->leeway !== null && $this->leeway < 0) {
            throw new InvalidArgumentException('Leeway must not be negative');
        }
    }
}
