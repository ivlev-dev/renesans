<?php

declare(strict_types=1);

namespace Renesans\Jwt\Key;

use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Exception\JwtException;
use Renesans\Jwt\Exception\UnsupportedAlgorithmException;

final class HmacKey implements KeyInterface
{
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

        return $algorithm->isHmac();
    }
}
