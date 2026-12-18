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

    protected function user(
        string $id = 'user-1',
        ?string $passwordHash = null,
        array $roles = ['user'],
        array $permissions = [],
        array $attributes = [],
    ): GenericUser {
        return new GenericUser($id, $passwordHash, $roles, $permissions, $attributes);
    }

    protected function jwtManager(?Closure $clock = null): JwtManager
    {
        if ($clock !== null) {
            return new JwtManager(new HmacKey('test-jwt-secret'), JwtOptions::withClock($clock));
        }

        return new JwtManager(new HmacKey('test-jwt-secret'));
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
