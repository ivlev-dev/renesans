<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\Contracts\UserInterface;
use Renesans\Jwt\Exception\JwtException;
use Renesans\Jwt\JwtManager;

final class JwtGuard implements GuardInterface
{
    /**
     * @var \Closure(): int
     */
    private readonly \Closure $clock;

    public function __construct(
        private readonly UserProviderInterface $provider,
        private readonly JwtManager $jwt,
        private readonly string $principalClaim = 'sub',
        ?\Closure $clock = null,
    ) {
        if ($principalClaim === '') {
            throw new InvalidArgumentException('Principal claim must not be empty.');
        }

        $this->clock = $clock ?? static fn (): int => time();
    }

    public function authenticate(ServerRequestInterface $request): ?UserInterface
    {
        $token = self::bearerToken($request);

        if ($token === null) {
            return null;
        }

        return $this->authenticateToken($token);
    }

    public function authenticateToken(string $token): ?UserInterface
    {
        try {
            $jwt = $this->jwt->validate($token);
        } catch (JwtException) {
            return null;
        }

        $principal = $jwt->getClaim($this->principalClaim);

        if (is_int($principal)) {
            $principal = (string) $principal;
        }

        if (!is_string($principal) || $principal === '') {
            return null;
        }

        return $this->provider->retrieveById($principal);
    }

    public function login(ServerRequestInterface $request, UserInterface $user): void
    {
        throw new AuthenticationException('JWT guard is stateless and does not support login.');
    }

    public function logout(ServerRequestInterface $request): void
    {
        throw new AuthenticationException('JWT guard is stateless and does not support logout.');
    }

    /**
     * @param array<string, mixed> $extraClaims
     */
    public function issueToken(UserInterface $user, ?int $ttl = 3600, array $extraClaims = []): string
    {
        if ($ttl !== null && $ttl < 0) {
            throw new InvalidArgumentException('Token TTL must not be negative.');
        }

        $now = ($this->clock)();
        $claims = $extraClaims;
        unset($claims['sub'], $claims['iat'], $claims['exp']);
        $claims['sub'] = $user->getAuthIdentifier();
        $claims['iat'] = $now;

        if ($ttl !== null && $ttl > 0) {
            $claims['exp'] = $now + $ttl;
        }

        if (!array_key_exists('jti', $claims) || !is_string($claims['jti']) || $claims['jti'] === '') {
            $claims['jti'] = bin2hex(random_bytes(16));
        }

        return $this->jwt->issue($claims);
    }

    public function principalClaim(): string
    {
        return $this->principalClaim;
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    public static function hasBearer(ServerRequestInterface $request): bool
    {
        return self::bearerToken($request) !== null;
    }

    public static function bearerToken(ServerRequestInterface $request): ?string
    {
        foreach ($request->getHeader('Authorization') as $header) {
            if (str_starts_with($header, 'Bearer ')) {
                $token = rtrim(substr($header, 7), " \t\n\r\f\v");

                if ($token !== '' && strcspn($token, " \t\n\r\f\v") === strlen($token)) {
                    return $token;
                }
            }

            if (preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $matches) === 1) {
                return $matches[1];
            }
        }

        return null;
    }
}
