<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Authorization;

interface AuthorizationDecisionInterface
{
    public function resolve(AuthorizationRequest $request): AuthorizationRequestResult;
}
