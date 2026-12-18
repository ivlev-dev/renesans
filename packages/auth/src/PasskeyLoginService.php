<?php

declare(strict_types=1);

namespace Renesans\Auth;

use Psr\Http\Message\ServerRequestInterface;
use Renesans\WebAuthn\AuthenticationOptions;
use Renesans\WebAuthn\AuthenticationResponse;
use Renesans\WebAuthn\RegistrationOptions;
use Renesans\WebAuthn\RegistrationResponse;
use Renesans\WebAuthn\RegisteredCredential;
use Renesans\WebAuthn\WebAuthnManager;

class PasskeyLoginService
{
    /**
     * @var \Closure(): int
     */
    private readonly \Closure $clock;

    public function __construct(
        protected readonly WebAuthnManager $webauthn,
        protected readonly UserProviderInterface $provider,
        protected readonly AuthManager $authManager,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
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
        $credential = $this->webauthn->finishRegistration($response);
        $this->requireUser($credential->userId);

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
        $authenticated = $this->webauthn->finishAuthentication($response);
        $user = $this->provider->retrieveById($authenticated->userId);

        if ($user === null) {
            throw new PasskeyException('User for passkey credential not found.');
        }

        $this->authManager->login($request, $user, $remember);

        return new PasskeyAuthenticationResult($authenticated, $user, $remember);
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
