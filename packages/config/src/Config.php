<?php

declare(strict_types=1);

namespace Renesans\Config;

use Renesans\Config\Exception\ConfigException;

final class Config
{
    /**
     * @var array<array-key, mixed>
     */
    private array $values;

    /**
     * @param array<array-key, mixed> $values
     */
    public function __construct(array $values = [])
    {
        $this->values = self::normalize($values);
    }

    /**
     * @param array<array-key, mixed> $values
     */
    public static function fromArray(array $values): self
    {
        return new self($values);
    }

    public static function fromDirectory(string $directory, ?Env $env = null): self
    {
        if (!is_dir($directory)) {
            throw new ConfigException(sprintf('Configuration directory not found: %s', $directory));
        }

        $files = glob(rtrim($directory, '/\\') . '/*.php');

        if ($files === false) {
            throw new ConfigException(sprintf('Unable to read configuration directory: %s', $directory));
        }

        sort($files, SORT_STRING);

        $values = [];

        foreach ($files as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            $values[$name] = self::loadFile($file, $env);
        }

        return new self($values);
    }

    public static function fromFile(string $path, ?Env $env = null): self
    {
        return new self(self::loadFile($path, $env));
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if ($key === '') {
            return $this->values;
        }

        if (array_key_exists($key, $this->values)) {
            return $this->values[$key];
        }

        $dot = strpos($key, '.');

        if ($dot === false) {
            return $default;
        }

        $current = $this->values;
        $position = 0;
        $length = strlen($key);

        while (true) {
            if (!is_array($current)) {
                return $default;
            }

            if ($position > 0) {
                $remaining = substr($key, $position);

                if (array_key_exists($remaining, $current)) {
                    return $current[$remaining];
                }
            }

            $dot = strpos($key, '.', $position);

            if ($dot === false) {
                $segment = $position === 0 ? $key : substr($key, $position);

                if (!array_key_exists($segment, $current)) {
                    return $default;
                }

                $current = $current[$segment];
                break;
            }

            $segment = substr($key, $position, $dot - $position);

            if (!array_key_exists($segment, $current)) {
                return $default;
            }

            $current = $current[$segment];
            $position = $dot + 1;
        }

        return $current;
    }

    public function has(string $key): bool
    {
        if ($key === '') {
            return $this->values !== [];
        }

        if (array_key_exists($key, $this->values)) {
            return true;
        }

        $dot = strpos($key, '.');

        if ($dot === false) {
            return false;
        }

        $current = $this->values;
        $position = 0;

        while (true) {
            if (!is_array($current)) {
                return false;
            }

            if ($position > 0) {
                $remaining = substr($key, $position);

                if (array_key_exists($remaining, $current)) {
                    return true;
                }
            }

            $dot = strpos($key, '.', $position);

            if ($dot === false) {
                $segment = $position === 0 ? $key : substr($key, $position);

                return array_key_exists($segment, $current);
            }

            $segment = substr($key, $position, $dot - $position);

            if (!array_key_exists($segment, $current)) {
                return false;
            }

            $current = $current[$segment];
            $position = $dot + 1;
        }
    }

    public function set(string $key, mixed $value): void
    {
        if ($key === '') {
            throw new ConfigException('Configuration key cannot be empty');
        }

        $segments = explode('.', $key);
        $last = array_pop($segments);
        $current = &$this->values;

        foreach ($segments as $segment) {
            if (!isset($current[$segment]) || !is_array($current[$segment])) {
                $current[$segment] = [];
            }

            $current = &$current[$segment];
        }

        $current[$last] = $value;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function all(): array
    {
        return $this->values;
    }

    public function with(string $key, mixed $value): self
    {
        $copy = clone $this;
        $copy->set($key, $value);

        return $copy;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function loadFile(string $path, ?Env $env): array
    {
        if (!is_file($path)) {
            throw new ConfigException(sprintf('Configuration file not found: %s', $path));
        }

        $result = (static function (string $__path, ?Env $__env): mixed {
            $env = $__env;

            return require $__path;
        })($path, $env);

        if (!is_array($result)) {
            throw new ConfigException(sprintf('Configuration file must return an array: %s', $path));
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private static function normalize(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = self::normalize($value);
            }
        }

        return $values;
    }
}
