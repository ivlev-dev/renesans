<?php

declare(strict_types=1);

namespace Renesans\Auth\Audit;

use Closure;
use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;

final class AuditTrail
{
    /**
     * @var Closure(): int
     */
    private readonly Closure $clock;

    /**
     * @param Closure(): int|null $clock
     */
    public function __construct(
        private readonly AuditLogInterface $log = new NullAuditLog(),
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public static function resolve(AuditLogInterface|self|null $audit, ?Closure $clock = null): self
    {
        if ($audit instanceof self) {
            return $audit;
        }

        return new self($audit ?? new NullAuditLog(), $clock);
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
            ip: $request !== null ? self::clientIp($request) : null,
            requestId: $request !== null ? self::requestId($request) : null,
            outcome: $outcome,
            metadata: $metadata,
        );

        $this->log->record($event);

        return $event;
    }

    public function log(): AuditLogInterface
    {
        return $this->log;
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    private static function clientIp(ServerRequestInterface $request): ?string
    {
        $params = $request->getServerParams();
        $remote = $params['REMOTE_ADDR'] ?? null;

        return is_string($remote) && $remote !== '' ? $remote : null;
    }

    private static function requestId(ServerRequestInterface $request): ?string
    {
        $attribute = $request->getAttribute('requestId');

        if (is_string($attribute) && $attribute !== '') {
            return $attribute;
        }

        foreach ($request->getHeader('X-Request-Id') as $header) {
            $value = trim($header);

            if ($value !== '' && str_contains($value, "\0") === false) {
                return $value;
            }
        }

        return null;
    }
}
