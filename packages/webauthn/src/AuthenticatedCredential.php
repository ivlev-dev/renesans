<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

final readonly class AuthenticatedCredential
{
    public function __construct(
        public Credential $credential,
        public string $userId,
        public int $newSignCount,
        public bool $userVerified,
        public bool $backupEligible,
        public bool $backupState,
    ) {
    }
}
