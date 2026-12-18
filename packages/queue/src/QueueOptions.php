<?php

declare(strict_types=1);

namespace Renesans\Queue;

use InvalidArgumentException;

final readonly class QueueOptions
{
    public function __construct(
        public string $defaultQueue = 'default',
        public int $maxAttempts = 3,
        public int $retryBackoff = 1,
        public float $retryBackoffMultiplier = 2.0,
        public int $maxRetryBackoff = 3600,
        public int $visibilityTimeout = 60,
        public string $deadLetterQueueSuffix = 'failed',
        public int $reserveTimeout = 30,
    ) {
        if (trim($this->defaultQueue) === '') {
            throw new InvalidArgumentException('Default queue name must not be empty');
        }

        if ($this->maxAttempts < 1) {
            throw new InvalidArgumentException('Max attempts must be at least 1');
        }

        if ($this->retryBackoff < 0) {
            throw new InvalidArgumentException('Retry backoff must not be negative');
        }

        if (!is_finite($this->retryBackoffMultiplier) || $this->retryBackoffMultiplier < 1.0) {
            throw new InvalidArgumentException('Retry backoff multiplier must be a finite number greater than or equal to 1');
        }

        if ($this->maxRetryBackoff < 0) {
            throw new InvalidArgumentException('Max retry backoff must not be negative');
        }

        if ($this->visibilityTimeout < 1) {
            throw new InvalidArgumentException('Visibility timeout must be at least 1 second');
        }

        if (preg_match('/^[A-Za-z0-9_.-]*$/D', $this->deadLetterQueueSuffix) !== 1) {
            throw new InvalidArgumentException('Dead letter queue suffix contains invalid characters');
        }

        if ($this->reserveTimeout < 0) {
            throw new InvalidArgumentException('Reserve timeout must not be negative');
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        $defaults = new self();

        return new self(
            defaultQueue: self::stringOption($config, 'default_queue', $defaults->defaultQueue),
            maxAttempts: self::intOption($config, 'max_attempts', $defaults->maxAttempts),
            retryBackoff: self::intOption($config, 'retry_backoff', $defaults->retryBackoff),
            retryBackoffMultiplier: self::floatOption(
                $config,
                'retry_backoff_multiplier',
                $defaults->retryBackoffMultiplier,
            ),
            maxRetryBackoff: self::intOption($config, 'max_retry_backoff', $defaults->maxRetryBackoff),
            visibilityTimeout: self::intOption($config, 'visibility_timeout', $defaults->visibilityTimeout),
            deadLetterQueueSuffix: self::stringOption(
                $config,
                'dead_letter_queue_suffix',
                $defaults->deadLetterQueueSuffix,
            ),
            reserveTimeout: self::intOption($config, 'reserve_timeout', $defaults->reserveTimeout),
        );
    }

    public function retryBackoffFor(int $attempts): int
    {
        $attempt = $attempts < 1 ? 1 : $attempts;
        $delay = $attempt === 1
            ? (float) $this->retryBackoff
            : $this->retryBackoff * ($this->retryBackoffMultiplier ** ($attempt - 1));

        if ($delay >= (float) $this->maxRetryBackoff) {
            return $this->maxRetryBackoff;
        }

        return max(0, (int) round($delay));
    }

    public function deadLetterQueue(string $queue): string
    {
        if ($this->deadLetterQueueSuffix === '') {
            return $queue;
        }

        $suffix = ':' . $this->deadLetterQueueSuffix;

        if (str_ends_with($queue, $suffix)) {
            return $queue;
        }

        return $queue . $suffix;
    }

    public function originalQueue(string $queue): string
    {
        if ($this->deadLetterQueueSuffix === '') {
            return $queue;
        }

        $suffix = ':' . $this->deadLetterQueueSuffix;

        if (str_ends_with($queue, $suffix) && strlen($queue) > strlen($suffix)) {
            return substr($queue, 0, -strlen($suffix));
        }

        return $queue;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function stringOption(array $config, string $key, string $default): string
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return $default;
        }

        if (!is_string($config[$key])) {
            throw new InvalidArgumentException(sprintf('Queue option "%s" must be a string', $key));
        }

        return $config[$key];
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function intOption(array $config, string $key, int $default): int
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return $default;
        }

        if (!is_int($config[$key]) && !(is_string($config[$key]) && preg_match('/^-?\d+$/', $config[$key]) === 1)) {
            throw new InvalidArgumentException(sprintf('Queue option "%s" must be an integer', $key));
        }

        return (int) $config[$key];
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function floatOption(array $config, string $key, float $default): float
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return $default;
        }

        if (!is_int($config[$key]) && !is_float($config[$key]) && !is_numeric($config[$key])) {
            throw new InvalidArgumentException(sprintf('Queue option "%s" must be numeric', $key));
        }

        return (float) $config[$key];
    }
}
