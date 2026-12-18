<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

interface CredentialStoreInterface
{
    public function save(Credential $credential): void;

    public function findByCredentialId(string $credentialId): ?Credential;

    /**
     * @return list<Credential>
     */
    public function findByUserId(string $userId): array;

    public function updateSignCount(string $credentialId, int $signCount): void;

    public function delete(string $credentialId): void;
}
