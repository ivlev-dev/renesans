<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Authorization;

interface AuthorizationRequestHandlerInterface
{
    public function handle(AuthorizationRequest $request): AuthorizationResponse;
}
