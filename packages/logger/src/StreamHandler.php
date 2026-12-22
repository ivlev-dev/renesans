<?php

declare(strict_types=1);

namespace Renesans\Logger;

use InvalidArgumentException;
use Psr\Log\LogLevel;
use Renesans\Logger\Exception\LoggerException;
use Throwable;

final class StreamHandler implements HandlerInterface
{
    /**
     * @var array<string, int>
     */
    private const LEVELS = [
        LogLevel::DEBUG => 0,
        LogLevel::INFO => 1,
        LogLevel::NOTICE => 2,
        LogLevel::WARNING => 3,
        LogLevel::ERROR => 4,
        LogLevel::CRITICAL => 5,
        LogLevel::ALERT => 6,
        LogLevel::EMERGENCY => 7,
    ];

    /**
     * @var resource|null
     */
    private mixed $stream = null;

    private readonly bool $owned;

    private readonly ?string $path;

    private readonly int $minLevelPriority;

    private readonly FormatterInterface $formatter;

    private readonly string $minLevel;

    private bool $closed = false;

    public function __construct(
        mixed $stream,
        ?FormatterInterface $formatter = null,
        string $minLevel = LogLevel::DEBUG,
    ) {
        $normalizedLevel = strtolower($minLevel);

        if (!isset(self::LEVELS[$normalizedLevel])) {
            throw new InvalidArgumentException("Invalid log level: $minLevel");
        }

        $this->minLevel = $normalizedLevel;
        $this->minLevelPriority = self::LEVELS[$normalizedLevel];
        $this->formatter = $formatter ?? new LineFormatter();

        if (is_resource($stream)) {
            if (get_resource_type($stream) !== 'stream') {
                throw new LoggerException('Log stream must be a stream resource');
            }

            $this->stream = $stream;
            $this->owned = false;
            $this->path = null;

            return;
        }

        if (!is_string($stream) || $stream === '') {
            throw new LoggerException('Log stream must be a resource, path or stderr/stdout');
        }

        if ($stream === 'stderr') {
            $this->stream = STDERR;
            $this->owned = false;
            $this->path = null;

            return;
        }

        if ($stream === 'stdout') {
            $this->stream = STDOUT;
            $this->owned = false;
            $this->path = null;

            return;
        }

        $this->owned = true;
        $this->path = $stream;
    }

    public function handle(LogRecord $record): void
    {
        if ($this->closed) {
            throw new LoggerException('Log handler is closed');
        }

        $priority = self::LEVELS[$record->level] ?? -1;

        if ($priority < $this->minLevelPriority) {
            return;
        }

        $line = $this->formatter->format($record) . "\n";
        $stream = $this->resolveStream();

        try {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $result = @fwrite($stream, $line);
        } catch (Throwable $error) {
            throw new LoggerException('Failed to write log record', 0, $error);
        }

        if ($result === false || $result === 0) {
            throw new LoggerException('Failed to write log record');
        }

        $length = strlen($line);

        if ($result >= $length) {
            return;
        }

        $written = $result;

        while ($written < $length) {
            try {
                // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
                $result = @fwrite($stream, substr($line, $written));
            } catch (Throwable $error) {
                throw new LoggerException('Failed to write log record', 0, $error);
            }

            if ($result === false || $result === 0) {
                throw new LoggerException('Failed to write log record');
            }

            $written += $result;
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        if (!$this->owned) {
            return;
        }

        if (is_resource($this->stream)) {
            fclose($this->stream);
        }

        $this->stream = null;
    }

    public function getFormatter(): FormatterInterface
    {
        return $this->formatter;
    }

    public function getMinLevel(): string
    {
        return $this->minLevel;
    }

    /**
     * @return resource
     */
    private function resolveStream(): mixed
    {
        if (is_resource($this->stream)) {
            return $this->stream;
        }

        if (!$this->owned || $this->path === null) {
            throw new LoggerException('Log stream is not available');
        }

        try {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $handle = @fopen($this->path, 'a');
        } catch (Throwable $error) {
            throw new LoggerException("Unable to open log stream: {$this->path}", 0, $error);
        }

        if ($handle === false) {
            throw new LoggerException("Unable to open log stream: {$this->path}");
        }

        $this->stream = $handle;

        return $handle;
    }
}
