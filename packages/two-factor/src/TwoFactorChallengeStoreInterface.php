<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use Psr\Http\Message\ServerRequestInterface;

interface TwoFactorChallengeStoreInterface
{
    public function get(ServerRequestInterface $request): ?TwoFactorChallenge;

    public function put(ServerRequestInterface $request, TwoFactorChallenge $challenge): void;

    public function remove(ServerRequestInterface $request): void;
}
