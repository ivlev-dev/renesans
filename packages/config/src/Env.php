<?php

declare(strict_types=1);

namespace Renesans\Config;

use Renesans\Config\Exception\EnvNotFoundException;

final class Env
{
    /**
     * @var array<string, string>
     */
    private array $values = [];

    private bool $tracking = false;

    private bool $allAccessed = false;

    /** @var array<string, true> */
    private array $accessed = [];

    /**
     * @param array<array-key, mixed> $values
     */
    public function __construct(array $values = [])
    {
        if ($values !== []) {
            $this->values = self::normalize($values);
        }
    }

    public function beginAccessTracking(): void
    {
        $this->tracking = true;
    }

    public function endAccessTracking(): void
    {
        $this->tracking = false;
    }

    /**
     * @return list<string>
     */
    public function accessedKeys(): array
    {
        $keys = array_keys($this->accessed);
        sort($keys, SORT_STRING);

        return $keys;
    }

    public function accessedAll(): bool
    {
        return $this->allAccessed;
    }

    /**
     * @return array<string, string>
     */
    public function snapshot(): array
    {
        return $this->values;
    }

    public static function fromGlobals(): self
    {
        $values = [];
        $fromGetenv = getenv();

        self::normalizeInto($values, $fromGetenv);
        self::normalizeInto($values, $_SERVER);
        self::normalizeInto($values, $_ENV);

        return self::fromNormalized($values);
    }

    public function withFile(string $path, bool $override = false): self
    {
        if (!is_file($path)) {
            throw new EnvNotFoundException(sprintf('Environment file not found: %s', $path));
        }

        return $this->with(Dotenv::parseFile($path), $override);
    }

    /**
     * @param array<array-key, mixed> $values
     */
    public function with(array $values, bool $override = false): self
    {
        $normalized = self::normalize($values);
        $merged = $override ? array_replace($this->values, $normalized) : $this->values + $normalized;

        return self::fromNormalized($merged);
    }

    public function get(string $name, ?string $default = null): ?string
    {
        $this->remember($name);

        return $this->values[$name] ?? $default;
    }

    public function has(string $name): bool
    {
        $this->remember($name);

        return array_key_exists($name, $this->values);
    }

    public function require(string $name): string
    {
        $this->remember($name);

        if (!array_key_exists($name, $this->values)) {
            throw new EnvNotFoundException(sprintf('Environment variable "%s" is not defined', $name));
        }

        return $this->values[$name];
    }

    public function bool(string $name, bool $default = false): bool
    {
        $this->remember($name);

        if (!array_key_exists($name, $this->values)) {
            return $default;
        }

        $value = strtolower(trim($this->values[$name]));

        return match ($value) {
            'true', '1', 'yes', 'on' => true,
            'false', '0', 'no', 'off' => false,
            default => $default,
        };
    }

    public function int(string $name, int $default = 0): int
    {
        $this->remember($name);

        if (!array_key_exists($name, $this->values)) {
            return $default;
        }

        $value = trim($this->values[$name]);

        if (preg_match('/^[+-]?\d+$/', $value) !== 1) {
            return $default;
        }

        $filtered = filter_var($value, FILTER_VALIDATE_INT);

        return $filtered === false ? $default : $filtered;
    }

    public function float(string $name, float $default = 0.0): float
    {
        $this->remember($name);

        if (!array_key_exists($name, $this->values)) {
            return $default;
        }

        $value = trim($this->values[$name]);

        if (!is_numeric($value)) {
            return $default;
        }

        return (float) $value;
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        if ($this->tracking) {
            $this->allAccessed = true;
        }

        return $this->values;
    }

    public function applyToProcess(): void
    {
        foreach ($this->values as $name => $value) {
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
            putenv($name . '=' . $value);
        }
    }

    private function remember(string $name): void
    {
        if ($this->tracking) {
            $this->accessed[$name] = true;
        }
    }

    /**
     * @param array<array-key, mixed> $values
     * @return self
     */
    private static function fromNormalized(array $values): self
    {
        $env = new self();
        $env->values = $values;

        return $env;
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<string, string>
     */
    private static function normalize(array $values): array
    {
        $normalized = [];
        self::normalizeInto($normalized, $values);

        /** @var array<string, string> $normalized */
        return $normalized;
    }

    /**
     * @param array<array-key, string> $normalized
     * @param array<array-key, mixed> $values
     */
    private static function normalizeInto(array &$normalized, array $values): void
    {
        foreach ($values as $name => $value) {
            if (is_string($value)) {
                $normalized[$name] = $value;
                continue;
            }

            if (is_bool($value)) {
                $normalized[$name] = $value ? '1' : '0';
                continue;
            }

            if (is_int($value) || is_float($value)) {
                $normalized[$name] = (string) $value;
                continue;
            }
        }
    }
}
