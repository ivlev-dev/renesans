<?php

declare(strict_types=1);

namespace Renesans\Auth\Audit;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

final class PsrAuditLogger implements AuditLogInterface
{
    /**
     * @var array<string, true>
     */
    private const array LEVELS = [
        LogLevel::DEBUG => true,
        LogLevel::INFO => true,
        LogLevel::NOTICE => true,
        LogLevel::WARNING => true,
        LogLevel::ERROR => true,
        LogLevel::CRITICAL => true,
        LogLevel::ALERT => true,
        LogLevel::EMERGENCY => true,
    ];

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly string $level = LogLevel::INFO,
        private readonly string $failureLevel = LogLevel::WARNING,
    ) {
        if (!isset(self::LEVELS[$this->level])) {
            throw new InvalidArgumentException(sprintf('Invalid audit log level "%s".', $this->level));
        }

        if (!isset(self::LEVELS[$this->failureLevel])) {
            throw new InvalidArgumentException(sprintf('Invalid audit failure log level "%s".', $this->failureLevel));
        }
    }

    public function record(AuditEvent $event): void
    {
        $level = in_array($event->outcome, [AuditOutcome::FAILURE, AuditOutcome::DENIED], true)
            ? $this->failureLevel
            : $this->level;

        $this->logger->log($level, 'auth.audit {action} {outcome}', [
            'action' => $event->action,
            'outcome' => $event->outcome,
            'audit' => $event->toArray(),
        ]);
    }
}
