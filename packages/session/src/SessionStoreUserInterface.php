<?php

declare(strict_types=1);

namespace Renesans\Session;

interface SessionStoreUserInterface
{
    public function destroyForUser(string $userId, string $sessionKey = 'auth.user_id'): int;
}
