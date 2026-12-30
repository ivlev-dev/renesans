<?php

declare(strict_types=1);

namespace Renesans\Logger;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Renesans\Logger\Internal\ValueNormalizer;
use Stringable;
use Throwable;

final class Logger implements LoggerInterface
{
    /**
     * @var array<string, true>
     */
    private const LEVELS = [
        LogLevel::DEBUG => true,
        LogLevel::INFO => true,
        LogLevel::NOTICE => true,
        LogLevel::WARNING => true,
        LogLevel::ERROR => true,
        LogLevel::CRITICAL => true,
        LogLevel::ALERT => true,
        LogLevel::EMERGENCY => true,
    ];

    /**
     * @var list<HandlerInterface>
     */
    private readonly array $handlers;

    /**
     * @param array<array-key, mixed> $handlers
     */
    public function __construct(
        private readonly string $channel = 'app',
        array $handlers = [],
    ) {
        if (trim($channel) === '') {
            throw new InvalidArgumentException('Log channel must not be empty');
        }

        $validated = [];

        foreach ($handlers as $handler) {
            if (!$handler instanceof HandlerInterface) {
                throw new InvalidArgumentException('All handlers must implement ' . HandlerInterface::class);
            }

            $validated[] = $handler;
        }

        $this->handlers = $validated;
    }

    public function emergency(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::EMERGENCY, $message, $context);
    }

    public function alert(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::ALERT, $message, $context);
    }

    public function critical(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::CRITICAL, $message, $context);
    }

    public function error(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::ERROR, $message, $context);
    }

    public function warning(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::WARNING, $message, $context);
    }

    public function notice(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::NOTICE, $message, $context);
    }

    public function info(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::INFO, $message, $context);
    }

    public function debug(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::DEBUG, $message, $context);
    }

    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        if (!is_string($level)) {
            throw new InvalidArgumentException('Log level must be a string');
        }

        if (isset(self::LEVELS[$level])) {
            $normalizedLevel = $level;
        } else {
            $normalizedLevel = strtolower($level);

            if (!isset(self::LEVELS[$normalizedLevel])) {
                throw new InvalidArgumentException("Invalid log level: $level");
            }
        }

        $record = new LogRecord(
            $this->channel,
            $normalizedLevel,
            $this->interpolate((string) $message, $context),
            $context,
        );

        foreach ($this->handlers as $handler) {
            try {
                $handler->handle($record);
            } catch (Throwable) {
                continue;
            }
        }
    }

    public function withChannel(string $channel): self
    {
        return new self($channel, $this->handlers);
    }

    public function getChannel(): string
    {
        return $this->channel;
    }

    /**
     * @return list<HandlerInterface>
     */
    public function getHandlers(): array
    {
        return $this->handlers;
    }

    /**
     * @param array<array-key, mixed> $context
     */
    private function interpolate(string $message, array $context): string
    {
        if ($context === [] || !str_contains($message, '{')) {
            return $message;
        }

        $replacements = [];
        $seen = [];

        foreach ($context as $key => $value) {
            $placeholder = '{' . $key . '}';

            if (!str_contains($message, $placeholder)) {
                continue;
            }

            $replacements[$placeholder] = ValueNormalizer::isSensitiveKey($key)
                ? ValueNormalizer::REDACTED
                : $this->stringify($value, $seen);
        }

        if ($replacements === []) {
            return $message;
        }

        return strtr($message, $replacements);
    }

    /**
     * @param array<int, true> $seen
     */
    private function stringify(mixed $value, array &$seen): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if ($value instanceof Stringable) {
            $id = spl_object_id($value);

            if (isset($seen[$id])) {
                return '[recursion]';
            }

            $seen[$id] = true;

            try {
                return (string) $value;
            } catch (Throwable) {
                return '[object ' . $value::class . ']';
            } finally {
                unset($seen[$id]);
            }
        }

        if (is_array($value) || is_object($value)) {
            return ValueNormalizer::encode($value);
        }

        if (is_resource($value)) {
            return 'resource(' . get_resource_type($value) . ')';
        }

        return (string) $value;
    }
}
