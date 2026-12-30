<?php

declare(strict_types=1);

namespace Renesans\Auth;

use Renesans\Auth\Audit\AuditAction;
use Renesans\Auth\Audit\AuditLogInterface;
use Renesans\Auth\Audit\AuditOutcome;
use Renesans\Auth\Audit\AuditTrail;
use Renesans\Auth\Contracts\UserInterface;
use Renesans\Password\PasswordHasher;

final class PasswordAuthenticator
{
    private readonly AuditTrail $audit;

    public function __construct(
        private readonly UserProviderInterface $provider,
        private readonly PasswordHasher $hasher,
        AuditLogInterface|AuditTrail|null $audit = null,
    ) {
        $this->audit = AuditTrail::resolve($audit);
    }

    /**
     * @param array<string, mixed> $credentials
     */
    public function validate(array $credentials): ?UserInterface
    {
        $password = $credentials['password'] ?? null;

        if (!is_string($password) || $password === '') {
            return null;
        }

        $fields = $credentials;
        unset($fields['password']);

        $user = $this->provider->retrieveByCredentials($fields);

        if ($user === null) {
            $this->hasher->verifyDummy($password);

            return null;
        }

        $hash = $user->getAuthPassword() ?? '';
        $info = $hash !== '' ? $this->hasher->info($hash) : null;

        if ($info === null || !$this->hasher->verifyWithInfo($password, $hash, $info)) {
            if ($info === null) {
                $this->hasher->verifyDummy($password);
            }

            return null;
        }

        if (!$this->hasher->needsRehashWithInfo($hash, $info)) {
            return $user;
        }

        $newHash = $this->hasher->hash($password);
        $this->provider->updatePassword($user, $newHash);
        $userId = $user->getAuthIdentifier();
        $this->audit->record(
            AuditAction::PASSWORD_CHANGED,
            AuditOutcome::SUCCESS,
            actorId: $userId,
            actorType: AuditAction::ACTOR_USER,
            resource: 'user:' . $userId,
            metadata: ['reason' => 'rehash'],
        );

        return $user->withPassword($newHash);
    }
}
