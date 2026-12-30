<?php

declare(strict_types=1);

namespace Renesans\Jwt;

use Closure;
use InvalidArgumentException;
use Renesans\Jwt\Exception\JwtException;

final readonly class JwtOptions
{
    /**
     * @param string|list<string>|null $issuer
     * @param string|list<string>|null $audience
     * @param list<string> $requiredClaims
     */
    public function __construct(
        public int $leeway = 0,
        public string|array|null $issuer = null,
        public string|array|null $audience = null,
        public array $requiredClaims = [],
        public ?Algorithm $algorithm = null,
        public ?string $typ = 'JWT',
        private ?Closure $clock = null,
        public bool $requireExpiration = true,
        public int $maxTokenLength = 262144,
    ) {
        if ($this->leeway < 0) {
            throw new InvalidArgumentException('Leeway must not be negative');
        }

        if ($this->maxTokenLength < 1) {
            throw new InvalidArgumentException('Max token length must be positive');
        }
    }

    /**
     * @param string|list<string>|null $issuer
     * @param string|list<string>|null $audience
     */
    public static function withClock(callable $clock, int $leeway = 0, string|array|null $issuer = null, string|array|null $audience = null, bool $requireExpiration = true): self
    {
        return new self(
            leeway: $leeway,
            issuer: $issuer,
            audience: $audience,
            clock: Closure::fromCallable($clock),
            requireExpiration: $requireExpiration,
        );
    }

    public function now(): int
    {
        if ($this->clock === null) {
            return time();
        }

        $now = ($this->clock)();

        if (!is_int($now)) {
            throw new JwtException('Clock must return an integer timestamp');
        }

        return $now;
    }
}
