<?php

declare(strict_types=1);

namespace Renesans\Auth\Audit;

use Closure;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Security\ClientIpResolver;

final class AuditTrail
{
    private const int MAX_REQUEST_ID_LENGTH = 128;

    private const int MAX_IP_LENGTH = 64;

    private const string CONTROL_CHARS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

    /**
     * @var Closure(): int
     */
    private readonly Closure $clock;

    private bool $nullLogWarned = false;

    /**
     * @param Closure(): int|null $clock
     */
    public function __construct(
        private readonly AuditLogInterface $log = new NullAuditLog(),
        ?Closure $clock = null,
        private readonly ?ClientIpResolver $ipResolver = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public static function resolve(
        AuditLogInterface|self|null $audit,
        ?Closure $clock = null,
        ?ClientIpResolver $ipResolver = null,
    ): self {
        if ($audit instanceof self) {
            return $audit;
        }

        return new self($audit ?? new NullAuditLog(), $clock, $ipResolver);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function record(
        string $action,
        string $outcome = AuditOutcome::SUCCESS,
        ?string $actorId = null,
        string $actorType = AuditAction::ACTOR_SYSTEM,
        ?ServerRequestInterface $request = null,
        ?string $resource = null,
        array $metadata = [],
    ): AuditEvent {
        $event = new AuditEvent(
            timestamp: $this->now(),
            actorId: $actorId,
            actorType: $actorType,
            action: $action,
            resource: $resource,
            ip: $request !== null ? $this->clientIp($request) : null,
            requestId: $request !== null ? self::requestId($request) : null,
            outcome: $outcome,
            metadata: $metadata,
        );

        if ($this->log instanceof NullAuditLog && !$this->nullLogWarned) {
            $this->nullLogWarned = true;

            if (getenv('APP_ENV') === 'production') {
                error_log('AuditTrail is configured with NullAuditLog: audit events are discarded in production.');
            }
        }

        $this->log->record($event);

        return $event;
    }

    public function log(): AuditLogInterface
    {
        return $this->log;
    }

    public function hasLog(): bool
    {
        return !$this->log instanceof NullAuditLog;
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    private function clientIp(ServerRequestInterface $request): ?string
    {
        if ($this->ipResolver !== null) {
            $resolved = $this->ipResolver->clientIp($request);

            if ($resolved === ClientIpResolver::UNKNOWN) {
                return null;
            }

            return strlen($resolved) <= self::MAX_IP_LENGTH ? $resolved : null;
        }

        $params = $request->getServerParams();
        $remote = $params['REMOTE_ADDR'] ?? null;

        if (!is_string($remote)) {
            return null;
        }

        $remote = trim($remote);

        if ($remote === '' || strcspn($remote, self::CONTROL_CHARS) !== strlen($remote) || strlen($remote) > self::MAX_IP_LENGTH) {
            return null;
        }

        return $remote;
    }

    private static function requestId(ServerRequestInterface $request): ?string
    {
        $attribute = $request->getAttribute('requestId');

        if (is_string($attribute)) {
            $normalized = self::normalizeRequestId($attribute);

            if ($normalized !== null) {
                return $normalized;
            }
        }

        foreach ($request->getHeader('X-Request-Id') as $header) {
            $normalized = self::normalizeRequestId($header);

            if ($normalized !== null) {
                return $normalized;
            }
        }

        return null;
    }

    private static function normalizeRequestId(string $value): ?string
    {
        $value = trim($value);

        if ($value === '' || strcspn($value, self::CONTROL_CHARS) !== strlen($value)) {
            return null;
        }

        if (strlen($value) > self::MAX_REQUEST_ID_LENGTH) {
            $value = substr($value, 0, self::MAX_REQUEST_ID_LENGTH);
        }

        return $value;
    }
}
