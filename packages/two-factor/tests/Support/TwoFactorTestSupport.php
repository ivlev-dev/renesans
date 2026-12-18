<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests\Support;

use Closure;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\ServerRequest;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\Session\Session;

trait TwoFactorTestSupport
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

    protected function request(?Session $session = null): ServerRequestInterface
    {
        $request = new ServerRequest('GET', 'https://example.com/');

        if ($session !== null) {
            $request = $request->withAttribute(Session::class, $session);
        }

        return $request;
    }
}
