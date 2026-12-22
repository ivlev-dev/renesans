<?php

declare(strict_types=1);

/**
 * BC-алиасы публичных классов renesans/auth-passkeys в старом namespace Renesans\Auth.
 * Passkey-интеграция вынесена из renesans/auth, чтобы auth не требовал renesans/webauthn.
 */

use Renesans\Auth\Passkeys\PasskeyAuthenticationResult;
use Renesans\Auth\Passkeys\PasskeyAuthenticator;
use Renesans\Auth\Passkeys\PasskeyException;
use Renesans\Auth\Passkeys\PasskeyLoginService;

$aliases = [
    PasskeyAuthenticationResult::class => 'Renesans\Auth\\PasskeyAuthenticationResult',
    PasskeyAuthenticator::class => 'Renesans\Auth\\PasskeyAuthenticator',
    PasskeyException::class => 'Renesans\Auth\\PasskeyException',
    PasskeyLoginService::class => 'Renesans\Auth\\PasskeyLoginService',
];

foreach ($aliases as $original => $alias) {
    if (!class_exists($alias, false)) {
        class_alias($original, $alias);
    }
}
