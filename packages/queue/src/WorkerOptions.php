<?php

declare(strict_types=1);

namespace Renesans\Queue;

use InvalidArgumentException;

final readonly class WorkerOptions
{
    public function __construct(
        public int $maxJobs = 0,
        public ?float $maxTime = null,
        public int $memoryLimitBytes = 0,
        public float $sleepSeconds = 0.1,
        public ?int $visibilityTimeout = null,
        public bool $stopWhenEmpty = false,
    ) {
        if ($this->maxJobs < 0) {
            throw new InvalidArgumentException('Worker max jobs must not be negative');
        }

        if ($this->maxTime !== null && (!is_finite($this->maxTime) || $this->maxTime < 0.0)) {
            throw new InvalidArgumentException('Worker max time must be a non-negative finite number');
        }

        if ($this->memoryLimitBytes < 0) {
            throw new InvalidArgumentException('Worker memory limit must not be negative');
        }

        if (!is_finite($this->sleepSeconds) || $this->sleepSeconds < 0.0) {
            throw new InvalidArgumentException('Worker sleep seconds must be a non-negative finite number');
        }

        if ($this->visibilityTimeout !== null && $this->visibilityTimeout < 1) {
            throw new InvalidArgumentException('Worker visibility timeout must be at least 1 second');
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        $defaults = new self();
        $maxTime = $defaults->maxTime;

        if (array_key_exists('max_time', $config) && $config['max_time'] !== null) {
            $value = $config['max_time'];

            if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
                throw new InvalidArgumentException('Worker option "max_time" must be numeric or null');
            }

            $maxTime = (float) $value;
        }

        $visibilityTimeout = $defaults->visibilityTimeout;

        if (array_key_exists('visibility_timeout', $config) && $config['visibility_timeout'] !== null) {
            $value = $config['visibility_timeout'];

            if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
                throw new InvalidArgumentException('Worker option "visibility_timeout" must be an integer or null');
            }

            $visibilityTimeout = (int) $value;
        }

        $stopWhenEmpty = $defaults->stopWhenEmpty;

        if (array_key_exists('stop_when_empty', $config)) {
            if (!is_bool($config['stop_when_empty'])) {
                throw new InvalidArgumentException('Worker option "stop_when_empty" must be a boolean');
            }

            $stopWhenEmpty = $config['stop_when_empty'];
        }

        return new self(
            maxJobs: self::intOption($config, 'max_jobs', $defaults->maxJobs),
            maxTime: $maxTime,
            memoryLimitBytes: self::intOption($config, 'memory_limit_bytes', $defaults->memoryLimitBytes),
            sleepSeconds: self::floatOption($config, 'sleep_seconds', $defaults->sleepSeconds),
            visibilityTimeout: $visibilityTimeout,
            stopWhenEmpty: $stopWhenEmpty,
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function intOption(array $config, string $key, int $default): int
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            throw new InvalidArgumentException(sprintf('Worker option "%s" must be an integer', $key));
        }

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function floatOption(array $config, string $key, float $default): float
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            throw new InvalidArgumentException(sprintf('Worker option "%s" must be numeric', $key));
        }

        return (float) $value;
    }
}
