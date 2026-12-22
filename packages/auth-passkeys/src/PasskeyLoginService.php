<?php

declare(strict_types=1);

namespace Renesans\Auth\Passkeys;

use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\Audit\AuditAction;
use Renesans\Auth\Audit\AuditLogInterface;
use Renesans\Auth\Audit\AuditOutcome;
use Renesans\Auth\Audit\AuditTrail;
use Renesans\Auth\AuthManager;
use Renesans\Auth\GenericUser;
use Renesans\Auth\UserInterface;
use Renesans\Auth\UserProviderInterface;
use Renesans\WebAuthn\AuthenticationOptions;
use Renesans\WebAuthn\AuthenticationResponse;
use Renesans\WebAuthn\CredentialStoreInterface;
use Renesans\WebAuthn\RegisteredCredential;
use Renesans\WebAuthn\RegistrationOptions;
use Renesans\WebAuthn\RegistrationResponse;
use Renesans\WebAuthn\WebAuthnManager;

class PasskeyLoginService
{
    /**
     * @var \Closure(): int
     */
    private readonly \Closure $clock;

    private readonly AuditTrail $audit;

    public function __construct(
        protected readonly WebAuthnManager $webauthn,
        protected readonly UserProviderInterface $provider,
        protected readonly AuthManager $authManager,
        ?\Closure $clock = null,
        private readonly ?CredentialStoreInterface $credentialStore = null,
        AuditLogInterface|AuditTrail|null $audit = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
        $this->audit = AuditTrail::resolve($audit, $this->clock);
    }

    /**
     * @param list<string>|null $excludeCredentialIds
     */
    public function beginRegistration(
        string $userId,
        string $userName,
        string $displayName,
        ?array $excludeCredentialIds = [],
    ): RegistrationOptions {
        $user = $this->requireUser($userId);
        $resolvedUserName = $userName !== '' ? $userName : $this->defaultUserName($user);
        $resolvedDisplayName = $displayName !== '' ? $displayName : $this->defaultDisplayName($user, $resolvedUserName);

        return $this->webauthn->beginRegistration(
            $userId,
            $resolvedUserName,
            $resolvedDisplayName,
            $excludeCredentialIds ?? [],
        );
    }

    /**
     * @param list<string>|null $excludeCredentialIds
     */
    public function beginRegistrationForUser(UserInterface $user, ?array $excludeCredentialIds = []): RegistrationOptions
    {
        $userName = $this->defaultUserName($user);

        return $this->beginRegistration(
            $user->getAuthIdentifier(),
            $userName,
            $this->defaultDisplayName($user, $userName),
            $excludeCredentialIds,
        );
    }

    /**
     * @param list<string>|null $excludeCredentialIds
     */
    public function registerPasskeyForUser(UserInterface $user, ?array $excludeCredentialIds = []): RegistrationOptions
    {
        return $this->beginRegistrationForUser($user, $excludeCredentialIds);
    }

    public function finishRegistration(RegistrationResponse $response): RegisteredCredential
    {
        try {
            $credential = $this->webauthn->finishRegistration($response);
            $this->requireUser($credential->userId);
        } catch (\Throwable $exception) {
            $this->audit->record(
                AuditAction::WEBAUTHN_REGISTRATION_FAILED,
                AuditOutcome::FAILURE,
                actorType: AuditAction::ACTOR_ANONYMOUS,
                resource: 'passkey',
                metadata: ['reason' => $exception::class],
            );

            throw $exception;
        }

        $this->audit->record(
            AuditAction::WEBAUTHN_REGISTERED,
            AuditOutcome::SUCCESS,
            actorId: $credential->userId,
            actorType: AuditAction::ACTOR_USER,
            resource: 'passkey:' . $credential->credentialId,
            metadata: [
                'credential_id' => $credential->credentialId,
                'user_id' => $credential->userId,
            ],
        );

        return $credential;
    }

    /**
     * @param string|array<string, mixed> $json
     */
    public function finishRegistrationFromJson(string|array $json): RegisteredCredential
    {
        $response = is_string($json) ? RegistrationResponse::fromJson($json) : RegistrationResponse::fromArray($json);

        return $this->finishRegistration($response);
    }

    /**
     * @param list<string>|null $allowCredentialIds
     */
    public function beginAuthentication(?string $userId = null, ?array $allowCredentialIds = null): AuthenticationOptions
    {
        if ($userId !== null) {
            $this->requireUser($userId);
        }

        return $this->webauthn->beginAuthentication($userId, $allowCredentialIds);
    }

    public function finishAuthentication(
        ServerRequestInterface $request,
        AuthenticationResponse $response,
        bool $remember = false,
    ): PasskeyAuthenticationResult {
        try {
            $authenticated = $this->webauthn->finishAuthentication($response);
            $user = $this->provider->retrieveById($authenticated->userId);

            if ($user === null) {
                throw new PasskeyException('User for passkey credential not found.');
            }
        } catch (\Throwable $exception) {
            $this->audit->record(
                AuditAction::WEBAUTHN_AUTH_FAILED,
                AuditOutcome::FAILURE,
                actorType: AuditAction::ACTOR_ANONYMOUS,
                request: $request,
                resource: 'passkey',
                metadata: ['reason' => $exception::class],
            );

            throw $exception;
        }

        $this->audit->record(
            AuditAction::WEBAUTHN_AUTHENTICATED,
            AuditOutcome::SUCCESS,
            actorId: $user->getAuthIdentifier(),
            actorType: AuditAction::ACTOR_USER,
            request: $request,
            resource: 'passkey:' . $authenticated->credential->credentialId,
            metadata: [
                'credential_id' => $authenticated->credential->credentialId,
                'user_id' => $user->getAuthIdentifier(),
            ],
        );

        $this->authManager->login($request, $user, $remember, 'passkey');

        return new PasskeyAuthenticationResult($authenticated, $user, $remember);
    }

    public function removePasskey(string $credentialId, ?string $userId = null): bool
    {
        if ($this->credentialStore === null) {
            throw new PasskeyException('Credential store is not configured for passkey removal.');
        }

        if ($credentialId === '' || str_contains($credentialId, "\0")) {
            throw new PasskeyException('Credential id must be a non-empty string without null bytes.');
        }

        $credential = $this->credentialStore->findByCredentialId($credentialId);

        if ($credential === null) {
            $this->audit->record(
                AuditAction::WEBAUTHN_REMOVE_FAILED,
                AuditOutcome::FAILURE,
                actorId: $userId,
                actorType: $userId !== null ? AuditAction::ACTOR_USER : AuditAction::ACTOR_SYSTEM,
                resource: 'passkey:' . $credentialId,
                metadata: ['credential_id' => $credentialId, 'reason' => 'not_found'],
            );

            return false;
        }

        if ($userId !== null && $credential->userId !== $userId) {
            $this->audit->record(
                AuditAction::WEBAUTHN_REMOVE_FAILED,
                AuditOutcome::DENIED,
                actorId: $userId,
                actorType: AuditAction::ACTOR_USER,
                resource: 'passkey:' . $credentialId,
                metadata: ['credential_id' => $credentialId, 'reason' => 'user_mismatch'],
            );

            return false;
        }

        $this->credentialStore->delete($credentialId);
        $this->audit->record(
            AuditAction::WEBAUTHN_REMOVED,
            AuditOutcome::SUCCESS,
            actorId: $credential->userId,
            actorType: AuditAction::ACTOR_USER,
            resource: 'passkey:' . $credentialId,
            metadata: ['credential_id' => $credentialId, 'user_id' => $credential->userId],
        );

        return true;
    }

    /**
     * @param string|array<string, mixed> $json
     */
    public function finishAuthenticationFromJson(
        ServerRequestInterface $request,
        string|array $json,
        bool $remember = false,
    ): PasskeyAuthenticationResult {
        $response = is_string($json) ? AuthenticationResponse::fromJson($json) : AuthenticationResponse::fromArray($json);

        return $this->finishAuthentication($request, $response, $remember);
    }

    public function webauthn(): WebAuthnManager
    {
        return $this->webauthn;
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    private function requireUser(string $userId): UserInterface
    {
        if ($userId === '' || str_contains($userId, "\0")) {
            throw new PasskeyException('User id must be a non-empty string without null bytes.');
        }

        $user = $this->provider->retrieveById($userId);

        if ($user === null) {
            throw new PasskeyException('User not found.');
        }

        return $user;
    }

    private function defaultUserName(UserInterface $user): string
    {
        if ($user instanceof GenericUser) {
            $name = $user->getName();
            $email = $user->getEmail();

            if ($name !== null && $name !== '') {
                return $name;
            }

            if ($email !== null && $email !== '') {
                return $email;
            }
        }

        return $user->getAuthIdentifier();
    }

    private function defaultDisplayName(UserInterface $user, string $fallback): string
    {
        if ($user instanceof GenericUser) {
            $name = $user->getName();

            if ($name !== null && $name !== '') {
                return $name;
            }
        }

        return $fallback;
    }
}
