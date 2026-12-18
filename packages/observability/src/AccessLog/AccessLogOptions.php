<?php

declare(strict_types=1);

namespace Renesans\Observability\AccessLog;

use InvalidArgumentException;
use Psr\Log\LogLevel;

final readonly class AccessLogOptions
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

    public string $level;

    /**
     * @var list<string>
     */
    public array $excludePaths;

    /**
     * @var list<string>
     */
    public array $trustedProxies;

    /**
     * @param array<array-key, mixed> $excludePaths
     * @param array<array-key, mixed> $trustedProxies
     */
    public function __construct(
        string $level = LogLevel::INFO,
        public AccessLogFormat $format = AccessLogFormat::Json,
        array $excludePaths = ['/health', '/health/live', '/health/ready', '/metrics'],
        array $trustedProxies = [],
    ) {
        if (!isset(self::LEVELS[strtolower($level)])) {
            throw new InvalidArgumentException("Invalid access log level: '$level'");
        }

        $this->level = strtolower($level);

        $paths = [];

        foreach ($excludePaths as $path) {
            if (!is_string($path) || $path === '') {
                throw new InvalidArgumentException('Excluded access log paths must be non-empty strings');
            }

            $paths[] = $path;
        }

        $this->excludePaths = $paths;

        $proxies = [];

        foreach ($trustedProxies as $proxy) {
            if (!is_string($proxy) || trim($proxy) === '') {
                throw new InvalidArgumentException('Trusted proxy must be a non-empty IP address or CIDR range');
            }

            $proxies[] = trim($proxy);
        }

        $this->trustedProxies = $proxies;
    }
}
