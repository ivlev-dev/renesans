<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;
use Renesans\Auth\Audit\AuditAction;
use Renesans\Auth\Audit\AuditLogInterface;
use Renesans\Auth\Audit\AuditOutcome;
use Renesans\Auth\Audit\AuditTrail;

final class ApiTokenManager
{
    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

    /**
     * @var \Closure(): int
     */
    private readonly \Closure $clock;

    private readonly int $prefixLength;

    private readonly int $selectorLength;

    private readonly int $secretLength;

    private readonly AuditTrail $audit;

    public function __construct(
        private readonly ApiTokenStoreInterface $store,
        private readonly ApiTokenOptions $options = new ApiTokenOptions(),
        ?\Closure $clock = null,
        AuditLogInterface|AuditTrail|null $audit = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
        $this->prefixLength = strlen($this->options->prefix);
        $this->selectorLength = intdiv($this->options->selectorBytes * 8 + 5, 6);
        $this->secretLength = intdiv($this->options->tokenBytes * 8 + 5, 6);
        $this->audit = AuditTrail::resolve($audit, $this->clock);
    }

    /**
     * @param list<string>|null $permissions
     * @param array<string, mixed> $metadata
     */
    public function issue(
        string $userId,
        string $name,
        ?array $permissions = null,
        ?int $expiresAt = null,
        array $metadata = [],
    ): IssuedApiToken {
        if ($userId === '' || str_contains($userId, "\0")) {
            throw new ApiTokenException('API token user id must be a non-empty string without null bytes.');
        }

        if ($name === '' || str_contains($name, "\0")) {
            throw new ApiTokenException('API token name must be a non-empty string without null bytes.');
        }

        $options = $this->options;
        $now = $this->now();
        $resolvedExpiresAt = $expiresAt;

        if ($resolvedExpiresAt === null && $options->defaultTtl !== null) {
            $resolvedExpiresAt = $now + $options->defaultTtl;
        }

        if ($resolvedExpiresAt !== null && $resolvedExpiresAt <= $now) {
            throw new ApiTokenException('API token expiration timestamp must be in the future.');
        }

        $selector = self::base64UrlEncode($this->randomBytes($options->selectorBytes));
        $secret = self::base64UrlEncode($this->randomBytes($options->tokenBytes));
        $plainToken = $options->prefix . $selector . '.' . $secret;
        $fingerprint = $options->prefix . substr($selector, 0, 8) . '...';

        try {
            $token = new ApiToken(
                id: $selector,
                name: $name,
                userId: $userId,
                permissions: $permissions ?? [],
                expiresAt: $resolvedExpiresAt,
                createdAt: $now,
                metadata: $metadata,
                tokenHash: hash('sha256', $plainToken),
                fingerprint: $fingerprint,
            );
        } catch (InvalidArgumentException $exception) {
            throw new ApiTokenException($exception->getMessage(), 0, $exception);
        }

        $this->store->save($token);
        $this->audit->record(
            AuditAction::API_TOKEN_ISSUED,
            AuditOutcome::SUCCESS,
            actorId: $userId,
            actorType: AuditAction::ACTOR_USER,
            resource: 'api_token:' . $token->id,
            metadata: [
                'token_id' => $token->id,
                'user_id' => $userId,
                'name' => $name,
                'permissions' => $token->permissions,
                'fingerprint' => $token->fingerprint,
                'expires_at' => $resolvedExpiresAt,
            ],
        );

        return new IssuedApiToken($token, $plainToken);
    }

    public function find(string $plainToken, ?int $now = null): ?ApiToken
    {
        $selector = $this->parseSelector($plainToken);

        if ($selector === null) {
            return null;
        }

        $token = $this->store->findBySelector($selector);

        if ($token === null) {
            return null;
        }

        if (!hash_equals($token->tokenHash, hash('sha256', $plainToken))) {
            return null;
        }

        $currentTime = $now ?? $this->now();

        if (!$token->isActive($currentTime)) {
            return null;
        }

        return $token;
    }

    public function verify(string $plainToken, ?int $now = null): ?ApiToken
    {
        return $this->find($plainToken, $now);
    }

    public function touch(string $id, ?int $now = null): void
    {
        $this->store->touchLastUsed($id, $now ?? $this->now());
    }

    public function revoke(string $id): ?ApiToken
    {
        if ($id === '' || str_contains($id, "\0")) {
            return null;
        }

        $token = $this->store->revoke($id, $this->now());
        $this->audit->record(
            AuditAction::API_TOKEN_REVOKED,
            $token !== null ? AuditOutcome::SUCCESS : AuditOutcome::FAILURE,
            actorId: $token?->userId,
            actorType: $token !== null ? AuditAction::ACTOR_USER : AuditAction::ACTOR_SYSTEM,
            resource: 'api_token:' . $id,
            metadata: ['token_id' => $id, 'user_id' => $token?->userId, 'reason' => $token !== null ? null : 'not_found'],
        );

        return $token;
    }

    public function revokeAllForUser(string $userId): int
    {
        if ($userId === '') {
            return 0;
        }

        $count = $this->store->revokeAllForUser($userId, $this->now());
        $this->audit->record(
            AuditAction::API_TOKEN_REVOKED_ALL,
            AuditOutcome::SUCCESS,
            actorId: $userId,
            actorType: AuditAction::ACTOR_USER,
            resource: 'user:' . $userId,
            metadata: ['user_id' => $userId, 'count' => $count],
        );

        return $count;
    }

    /**
     * @return list<ApiToken>
     */
    public function listForUser(string $userId): array
    {
        if ($userId === '') {
            return [];
        }

        return $this->store->listForUser($userId);
    }

    /**
     * @param list<string>|null $permissions
     * @param array<string, mixed> $metadata
     */
    public function rotate(
        ApiToken $token,
        ?string $name = null,
        ?array $permissions = null,
        ?int $expiresAt = null,
        ?array $metadata = null,
    ): IssuedApiToken {
        $now = $this->now();
        $resolvedExpiresAt = $expiresAt ?? $token->expiresAt;

        if ($resolvedExpiresAt !== null && $resolvedExpiresAt <= $now) {
            $resolvedExpiresAt = $this->options->defaultTtl !== null ? $now + $this->options->defaultTtl : null;
        }

        $issued = $this->issue(
            $token->userId,
            $name ?? $token->name,
            $permissions ?? $token->permissions,
            $resolvedExpiresAt,
            $metadata ?? $token->metadata,
        );

        if (!$token->isRevoked()) {
            $this->store->revoke($token->id, $now);
        }

        $this->audit->record(
            AuditAction::API_TOKEN_ROTATED,
            AuditOutcome::SUCCESS,
            actorId: $token->userId,
            actorType: AuditAction::ACTOR_USER,
            resource: 'api_token:' . $issued->token->id,
            metadata: [
                'old_token_id' => $token->id,
                'new_token_id' => $issued->token->id,
                'fingerprint' => $issued->token->fingerprint,
            ],
        );

        return $issued;
    }

    public function options(): ApiTokenOptions
    {
        return $this->options;
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    private function parseSelector(string $plainToken): ?string
    {
        if ($plainToken === '' || !str_starts_with($plainToken, $this->options->prefix)) {
            return null;
        }

        $expectedLength = $this->prefixLength + $this->selectorLength + 1 + $this->secretLength;

        if (strlen($plainToken) !== $expectedLength) {
            return null;
        }

        $rest = substr($plainToken, $this->prefixLength);

        if ($rest[$this->selectorLength] !== '.') {
            return null;
        }

        $selector = substr($rest, 0, $this->selectorLength);
        $secret = substr($rest, $this->selectorLength + 1);

        if (!$this->isValidPart($selector, $this->options->selectorBytes) || !$this->isValidPart($secret, $this->options->tokenBytes)) {
            return null;
        }

        return $selector;
    }

    private function isValidPart(string $part, int $bytes): bool
    {
        $length = strlen($part);

        if ($length === 0 || strspn($part, self::ALPHABET) !== $length || ($length & 3) === 1) {
            return false;
        }

        $normalized = strtr($part, '-_', '+/');
        $remainder = $length & 3;

        if ($remainder !== 0) {
            $normalized .= $remainder === 2 ? '==' : '=';
        }

        $decoded = base64_decode($normalized, true);

        if ($decoded === false || strlen($decoded) !== $bytes) {
            return false;
        }

        return self::base64UrlEncode($decoded) === $part;
    }

    private function randomBytes(int $length): string
    {
        if ($length < 1) {
            throw new ApiTokenException('API token random bytes length must be positive.');
        }

        return random_bytes($length);
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
