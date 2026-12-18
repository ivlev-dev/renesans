<?php

declare(strict_types=1);

namespace Renesans\Observability\Metrics;

use Closure;
use InvalidArgumentException;

final readonly class MetricsMiddlewareOptions
{
    /**
     * @var list<string>
     */
    public array $excludePaths;

    /**
     * @var array<string, true>
     */
    private array $excludeSet;

    /**
     * @var (Closure(string): mixed)|null
     */
    private ?Closure $normalizePath;

    /**
     * @param array<array-key, mixed> $excludePaths
     * @param callable|null $normalizePath
     */
    public function __construct(
        array $excludePaths = ['/health', '/health/live', '/health/ready', '/metrics'],
        public string $unmatchedRoute = 'unmatched',
        ?callable $normalizePath = null,
    ) {
        if ($unmatchedRoute === '') {
            throw new InvalidArgumentException('Unmatched route label must not be empty');
        }

        $normalized = [];

        foreach ($excludePaths as $path) {
            if (!is_string($path) || $path === '') {
                throw new InvalidArgumentException('Excluded metric paths must be non-empty strings');
            }

            $normalized[] = $path;
        }

        $this->excludePaths = $normalized;
        $this->excludeSet = $normalized === [] ? [] : array_fill_keys($normalized, true);
        $this->normalizePath = $normalizePath !== null ? Closure::fromCallable($normalizePath) : null;
    }

    public function isExcluded(string $path, ?string $route): bool
    {
        if (isset($this->excludeSet[$path])) {
            return true;
        }

        return $route !== null && isset($this->excludeSet[$route]);
    }

    public function normalizePath(string $path): ?string
    {
        if ($this->normalizePath === null) {
            return null;
        }

        $result = ($this->normalizePath)($path);

        if (!is_string($result)) {
            throw new InvalidArgumentException('normalizePath callable must return a string');
        }

        $result = trim($result);

        return $result === '' ? null : $result;
    }
}
