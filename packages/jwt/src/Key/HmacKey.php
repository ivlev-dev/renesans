<?php

declare(strict_types=1);

namespace Renesans\Jwt\Key;

use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Exception\JwtException;
use Renesans\Jwt\Exception\UnsupportedAlgorithmException;

final class HmacKey implements KeyInterface
{
    public const MIN_HS256_SECRET_BYTES = 32;
    public const MIN_HS384_SECRET_BYTES = 48;
    public const MIN_HS512_SECRET_BYTES = 64;

    public function __construct(
        #[\SensitiveParameter]
        private readonly string $secret,
        private readonly ?string $kid = null,
        private readonly ?Algorithm $algorithm = null,
    ) {
        if ($secret === '') {
            throw new JwtException('HMAC secret must not be empty');
        }

        if (preg_match('/-----BEGIN [A-Z0-9 ]+-----/', $secret) === 1) {
            throw new JwtException('HMAC secret must not be an asymmetric key PEM');
        }

        if ($algorithm !== null && !$algorithm->isHmac()) {
            throw new UnsupportedAlgorithmException(sprintf('Algorithm %s is not an HMAC algorithm', $algorithm->value));
        }

        $minimum = $algorithm !== null ? self::minimumLength($algorithm) : self::MIN_HS256_SECRET_BYTES;

        if (strlen($secret) < $minimum) {
            throw new JwtException(sprintf(
                'HMAC secret must be at least %d bytes%s',
                $minimum,
                $algorithm !== null ? ' for ' . $algorithm->value : '',
            ));
        }
    }

    public function kid(): ?string
    {
        return $this->kid;
    }

    public function algorithm(): ?Algorithm
    {
        return $this->algorithm;
    }

    public function keyType(): string
    {
        return 'oct';
    }

    public function secret(): string
    {
        return $this->secret;
    }

    public function supportsAlgorithm(Algorithm $algorithm): bool
    {
        if ($this->algorithm !== null && $this->algorithm !== $algorithm) {
            return false;
        }

        if (!$algorithm->isHmac()) {
            return false;
        }

        return strlen($this->secret) >= self::minimumLength($algorithm);
    }

    private static function minimumLength(Algorithm $algorithm): int
    {
        return match ($algorithm) {
            Algorithm::HS256 => self::MIN_HS256_SECRET_BYTES,
            Algorithm::HS384 => self::MIN_HS384_SECRET_BYTES,
            Algorithm::HS512 => self::MIN_HS512_SECRET_BYTES,
            default => throw new UnsupportedAlgorithmException(sprintf('Algorithm %s is not an HMAC algorithm', $algorithm->value)),
        };
    }
}
