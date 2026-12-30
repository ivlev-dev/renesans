<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

interface AtomicCredentialStoreInterface extends CredentialStoreInterface
{
    public function saveIfAbsent(Credential $credential): bool;
}
