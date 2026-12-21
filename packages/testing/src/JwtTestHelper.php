<?php

declare(strict_types=1);

namespace Renesans\Testing;

use InvalidArgumentException;
use Renesans\Jwt\Jwt;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\JwtValidationOptions;
use Renesans\Jwt\Key\HmacKey;

final class JwtTestHelper
{
    private readonly TestClock $clock;

    public function __construct(
        ?TestClock $clock = null,
        private readonly string $secret = 'renesans-test-jwt-secret-0123456789abcdef0123456789abcdef0123456789abcdef',
    ) {
        if (trim($this->secret) === '') {
            throw new InvalidArgumentException('JWT test secret must not be empty');
        }

        $this->clock = $clock ?? new TestClock();
    }

    public function clock(): TestClock
    {
        return $this->clock;
    }

    public function secret(): string
    {
        return $this->secret;
    }

    public function key(?string $secret = null): HmacKey
    {
        return new HmacKey($secret ?? $this->secret);
    }

    public function options(): JwtOptions
    {
        return JwtOptions::withClock($this->clock->toClosure());
    }

    public function manager(?JwtOptions $options = null, ?string $secret = null): JwtManager
    {
        return new JwtManager($this->key($secret), $options ?? $this->options());
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function issue(array $claims = [], ?string $subject = null, ?int $expiresIn = null): string
    {
        $payload = $claims;

        if ($subject !== null) {
            $payload['sub'] = $subject;
        }

        if ($expiresIn !== null) {
            $payload['exp'] = $this->clock->now() + $expiresIn;
        }

        return $this->manager()->issue($payload);
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function token(string $subject, array $claims = [], int $expiresIn = 3600): string
    {
        $payload = array_replace([
            'sub' => $subject,
            'exp' => $this->clock->now() + $expiresIn,
        ], $claims);

        return $this->manager()->issue($payload);
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function expiredToken(string $subject, array $claims = [], int $expiredSecondsAgo = 60): string
    {
        return $this->token($subject, $claims, -$expiredSecondsAgo);
    }

    public function decode(string $token, ?JwtValidationOptions $options = null): Jwt
    {
        return $this->manager()->validate($token, $options);
    }
}
