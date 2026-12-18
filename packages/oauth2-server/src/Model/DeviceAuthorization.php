<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Model;

use InvalidArgumentException;

final class DeviceAuthorization
{
    public const GRANT_TYPE = 'urn:ietf:params:oauth:grant-type:device_code';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_DENIED = 'denied';

    private string $status;

    private ?string $userId;

    private ?ScopeSet $approvedScopes;

    private int $interval;

    private ?int $lastPolledAt;

    private string $denyError;

    public function __construct(
        public readonly string $deviceCodeHash,
        public readonly string $userCode,
        public readonly string $clientId,
        public readonly ScopeSet $scopes,
        public readonly int $expiresAt,
        public readonly int $createdAt,
        string $status = self::STATUS_PENDING,
        ?string $userId = null,
        ?ScopeSet $approvedScopes = null,
        int $interval = 5,
        ?int $lastPolledAt = null,
        string $denyError = 'access_denied',
    ) {
        if ($deviceCodeHash === '') {
            throw new InvalidArgumentException('Device code hash must not be empty');
        }

        if ($userCode === '') {
            throw new InvalidArgumentException('User code must not be empty');
        }

        if ($clientId === '') {
            throw new InvalidArgumentException('Client id must not be empty');
        }

        if (!in_array($status, [self::STATUS_PENDING, self::STATUS_APPROVED, self::STATUS_DENIED], true)) {
            throw new InvalidArgumentException('Invalid device authorization status');
        }

        if ($interval < 0) {
            throw new InvalidArgumentException('Polling interval must not be negative');
        }

        $this->status = $status;
        $this->userId = $userId;
        $this->approvedScopes = $approvedScopes;
        $this->interval = $interval;
        $this->lastPolledAt = $lastPolledAt;
        $this->denyError = $denyError === '' ? 'access_denied' : $denyError;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function userId(): ?string
    {
        return $this->userId;
    }

    public function approvedScopes(): ScopeSet
    {
        return $this->approvedScopes ?? $this->scopes;
    }

    public function interval(): int
    {
        return $this->interval;
    }

    public function lastPolledAt(): ?int
    {
        return $this->lastPolledAt;
    }

    public function denyError(): string
    {
        return $this->denyError;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function isDenied(): bool
    {
        return $this->status === self::STATUS_DENIED;
    }

    public function isExpired(int $now): bool
    {
        return $this->expiresAt <= $now;
    }

    public function approve(string $userId, ?ScopeSet $scopes = null): void
    {
        if ($userId === '') {
            throw new InvalidArgumentException('Approving user id must not be empty');
        }

        if (!$this->isPending()) {
            throw new InvalidArgumentException('Device authorization is not pending');
        }

        $approved = $scopes ?? $this->scopes;

        if (!$approved->isSubsetOf($this->scopes)) {
            throw new InvalidArgumentException('Approved scopes exceed requested scopes');
        }

        $this->status = self::STATUS_APPROVED;
        $this->userId = $userId;
        $this->approvedScopes = $approved;
    }

    public function deny(string $error = 'access_denied'): void
    {
        if (!$this->isPending()) {
            throw new InvalidArgumentException('Device authorization is not pending');
        }

        $this->status = self::STATUS_DENIED;
        $this->denyError = $error === '' ? 'access_denied' : $error;
    }

    public function recordPoll(int $now): void
    {
        $this->lastPolledAt = $now;
    }

    public function increaseInterval(int $seconds = 5): void
    {
        $this->interval += $seconds;
    }

    public function formattedUserCode(): string
    {
        if (strlen($this->userCode) === 9 && $this->userCode[4] === '-') {
            return $this->userCode;
        }

        return substr($this->userCode, 0, 4) . '-' . substr($this->userCode, 4);
    }
}
