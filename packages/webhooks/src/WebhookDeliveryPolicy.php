<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use InvalidArgumentException;

final readonly class WebhookDeliveryPolicy
{
    public function __construct(
        public int $maxAttempts = 4,
        public int $baseDelaySeconds = 5,
        public int $maxDelaySeconds = 3600,
        public float $multiplier = 2.0,
        public float $jitterRatio = 0.2,
        public float $timeoutSeconds = 10.0,
        public int $maxResponseBytes = 65536,
        public int $responseSnippetBytes = 512,
        public bool $disableEndpointOnGone = true,
        public string $userAgent = 'Renesans Webhooks/0.1',
    ) {
        if ($this->maxAttempts < 1 || $this->maxAttempts > 20) {
            throw new InvalidArgumentException('Webhook delivery max_attempts must be between 1 and 20');
        }

        if ($this->baseDelaySeconds < 0) {
            throw new InvalidArgumentException('Webhook delivery base_delay_seconds must not be negative');
        }

        if ($this->maxDelaySeconds < $this->baseDelaySeconds || $this->maxDelaySeconds > 604800) {
            throw new InvalidArgumentException('Webhook delivery max_delay_seconds must be >= base_delay_seconds and <= 604800');
        }

        if (!is_finite($this->multiplier) || $this->multiplier < 1.0 || $this->multiplier > 10.0) {
            throw new InvalidArgumentException('Webhook delivery multiplier must be finite and between 1.0 and 10.0');
        }

        if (!is_finite($this->jitterRatio) || $this->jitterRatio < 0.0 || $this->jitterRatio > 1.0) {
            throw new InvalidArgumentException('Webhook delivery jitter_ratio must be finite and between 0.0 and 1.0');
        }

        if (!is_finite($this->timeoutSeconds) || $this->timeoutSeconds <= 0.0) {
            throw new InvalidArgumentException('Webhook delivery timeout_seconds must be a positive finite number');
        }

        if ($this->maxResponseBytes < 1) {
            throw new InvalidArgumentException('Webhook delivery max_response_bytes must be at least 1');
        }

        if ($this->responseSnippetBytes < 0 || $this->responseSnippetBytes > $this->maxResponseBytes) {
            throw new InvalidArgumentException(
                'Webhook delivery response_snippet_bytes must be between 0 and max_response_bytes',
            );
        }

        if (trim($this->userAgent) === '' || preg_match('/[\r\n\x00]/', $this->userAgent) === 1) {
            throw new InvalidArgumentException('Webhook delivery user_agent must be a non-empty single-line string');
        }
    }

    /**
     * Exponential backoff with symmetric proportional jitter, capped at maxDelaySeconds.
     *
     * @param (callable(): mixed)|null $random Returns a value in [0, 1]; defaults to a CSPRNG.
     */
    public function delayForAttempt(int $attempt, ?callable $random = null): int
    {
        if ($attempt < 1) {
            throw new InvalidArgumentException('Retry attempt number must be at least 1');
        }

        $exponential = $this->baseDelaySeconds * ($this->multiplier ** ($attempt - 1));
        $capped = min((float) $this->maxDelaySeconds, $exponential);
        $jitter = 0.0;

        if ($this->jitterRatio > 0.0 && $capped > 0.0) {
            if ($random !== null) {
                $sample = $random();
            } else {
                $sample = random_int(0, PHP_INT_MAX) / PHP_INT_MAX;
            }

            if (!is_int($sample) && !is_float($sample)) {
                throw new InvalidArgumentException('Retry jitter sampler must return a numeric value');
            }

            $unit = max(0.0, min(1.0, (float) $sample));
            $jitter = (($unit * 2.0) - 1.0) * $this->jitterRatio;
        }

        $delay = $capped * (1.0 + $jitter);
        $delay = max(0.0, min((float) $this->maxDelaySeconds, $delay));

        return (int) round($delay);
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        return new self(
            maxAttempts: self::intOption($config, 'max_attempts', 4),
            baseDelaySeconds: self::intOption($config, 'base_delay_seconds', 5),
            maxDelaySeconds: self::intOption($config, 'max_delay_seconds', 3600),
            multiplier: self::floatOption($config, 'multiplier', 2.0),
            jitterRatio: self::floatOption($config, 'jitter_ratio', 0.2),
            timeoutSeconds: self::floatOption($config, 'timeout_seconds', 10.0),
            maxResponseBytes: self::intOption($config, 'max_response_bytes', 65536),
            responseSnippetBytes: self::intOption($config, 'response_snippet_bytes', 512),
            disableEndpointOnGone: self::boolOption($config, 'disable_endpoint_on_gone', true),
            userAgent: self::stringOption($config, 'user_agent', 'Renesans Webhooks/0.1'),
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function intOption(array $config, string $key, int $default): int
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new InvalidArgumentException(sprintf("Configuration 'webhooks.%s' must be an integer", $key));
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function floatOption(array $config, string $key, float $default): float
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        throw new InvalidArgumentException(sprintf("Configuration 'webhooks.%s' must be numeric", $key));
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function boolOption(array $config, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        if (!is_bool($config[$key])) {
            throw new InvalidArgumentException(sprintf("Configuration 'webhooks.%s' must be a boolean", $key));
        }

        return $config[$key];
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function stringOption(array $config, string $key, string $default): string
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        if (!is_string($config[$key])) {
            throw new InvalidArgumentException(sprintf("Configuration 'webhooks.%s' must be a string", $key));
        }

        return $config[$key];
    }
}
