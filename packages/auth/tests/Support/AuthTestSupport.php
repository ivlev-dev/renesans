<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests\Support;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Auth\GenericUser;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\HmacKey;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;

trait AuthTestSupport
{
    private const JWT_SECRET = 'renesans-auth-test-jwt-secret-0123456789abcdef';

    protected function fastHasher(): PasswordHasher
    {
        return new PasswordHasher(new PasswordHasherOptions(
            memoryCost: 1024,
            timeCost: 1,
            threads: 1,
            bcryptCost: 4,
        ));
    }

    /**
     * @param int $now
     * @return Closure(): int
     */
    protected function clock(int &$now): Closure
    {
        return static function () use (&$now): int {
            return $now;
        };
    }

    /**
     * @param list<string> $roles
     * @param list<string> $permissions
     * @param array<string, mixed> $attributes
     */
    protected function user(
        string $id = 'user-1',
        ?string $passwordHash = null,
        array $roles = ['user'],
        array $permissions = [],
        array $attributes = [],
    ): GenericUser {
        return new GenericUser($id, $passwordHash, $roles, $permissions, $attributes);
    }

    protected function jwtManager(?Closure $clock = null, bool $requireExpiration = true): JwtManager
    {
        if ($clock !== null) {
            return new JwtManager(
                new HmacKey(self::JWT_SECRET),
                JwtOptions::withClock($clock, requireExpiration: $requireExpiration),
            );
        }

        return new JwtManager(
            new HmacKey(self::JWT_SECRET),
            new JwtOptions(requireExpiration: $requireExpiration),
        );
    }

    /**
     * @param Closure(ServerRequestInterface): ResponseInterface $callback
     */
    protected function handler(Closure $callback): RequestHandlerInterface
    {
        return new class ($callback) implements RequestHandlerInterface {
            /**
             * @param Closure(ServerRequestInterface): ResponseInterface $callback
             */
            public function __construct(private readonly Closure $callback)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->callback)($request);
            }
        };
    }
}
