<?php

declare(strict_types=1);

namespace Renesans\Http\Maintenance;

use InvalidArgumentException;

/**
 * Configuration for MaintenanceMiddleware.
 */
final readonly class MaintenanceOptions
{
    public int $retryAfterSeconds;

    public ?string $retryAfterDate;

    public ?string $secret;

    /**
     * @var list<string>
     */
    public array $allowIps;

    /**
     * @var list<string>
     */
    public array $trustedProxies;

    /**
     * @var list<string>
     */
    public array $exceptPaths;

    /**
     * @param int|string $retryAfter seconds or an absolute date/time (HTTP-date or strtotime-compatible)
     * @param array<array-key, mixed> $allowIps
     * @param array<array-key, mixed> $trustedProxies
     * @param array<array-key, mixed> $exceptPaths
     */
    public function __construct(
        int|string $retryAfter = 3600,
        array $allowIps = [],
        array $trustedProxies = [],
        ?string $secret = null,
        public string $secretHeader = 'X-Maintenance-Secret',
        public string $secretQuery = 'maintenance_secret',
        public string $secretCookie = 'maintenance_secret',
        array $exceptPaths = ['/health', '/health/*'],
        public string $title = 'Service Unavailable',
        public string $message = 'The service is temporarily unavailable for maintenance. Please try again later.',
    ) {
        if (is_int($retryAfter)) {
            if ($retryAfter < 0) {
                throw new InvalidArgumentException('Maintenance Retry-After seconds must not be negative');
            }

            $this->retryAfterSeconds = $retryAfter;
            $this->retryAfterDate = null;
        } else {
            $trimmed = trim($retryAfter);

            if ($trimmed === '') {
                throw new InvalidArgumentException('Maintenance Retry-After must not be empty');
            }

            if (ctype_digit($trimmed)) {
                $this->retryAfterSeconds = (int) $trimmed;
                $this->retryAfterDate = null;
            } else {
                $timestamp = strtotime($trimmed);

                if ($timestamp === false) {
                    throw new InvalidArgumentException("Invalid maintenance Retry-After date: '$retryAfter'");
                }

                $this->retryAfterSeconds = 0;
                $this->retryAfterDate = gmdate('D, d M Y H:i:s', $timestamp) . ' GMT';
            }
        }

        $this->allowIps = self::stringList($allowIps, 'allowIps');
        $this->trustedProxies = self::stringList($trustedProxies, 'trustedProxies');
        $this->exceptPaths = self::stringList($exceptPaths, 'exceptPaths');

        $this->secret = $secret !== null && $secret !== '' ? $secret : null;

        if (trim($this->secretHeader) === '') {
            throw new InvalidArgumentException('Maintenance secret header name must not be empty');
        }

        if ($this->secretQuery === '' || $this->secretCookie === '') {
            throw new InvalidArgumentException('Maintenance secret query/cookie names must not be empty');
        }

        if (trim($this->title) === '' || trim($this->message) === '') {
            throw new InvalidArgumentException('Maintenance title and message must not be empty');
        }
    }

    public function retryAfterHeader(): string
    {
        return $this->retryAfterDate ?? (string) $this->retryAfterSeconds;
    }

    /**
     * @param array<array-key, mixed> $values
     * @return list<string>
     */
    private static function stringList(array $values, string $name): array
    {
        $result = [];

        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new InvalidArgumentException("Maintenance option '$name' must contain only non-empty strings");
            }

            $result[] = trim($value);
        }

        return $result;
    }
}
