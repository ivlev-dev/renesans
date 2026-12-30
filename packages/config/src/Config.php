<?php

declare(strict_types=1);

namespace Renesans\Config;

use Renesans\Config\Exception\ConfigException;

final class Config
{
    private const int LOOKUP_CACHE_LIMIT = 256;

    /**
     * @var array<array-key, mixed>
     */
    private array $values;

    /** @var array<string, array{found: bool, value: mixed}> */
    private array $lookupCache = [];

    /** @var list<string> */
    private array $includedFiles = [];

    /**
     * @param array<array-key, mixed> $values
     * @param list<string> $includedFiles
     */
    public function __construct(array $values = [], array $includedFiles = [])
    {
        $this->values = self::normalize($values);
        $this->includedFiles = $includedFiles;
    }

    /**
     * @return list<string>
     */
    public function includedFiles(): array
    {
        return $this->includedFiles;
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
        $before = array_flip(get_included_files());

        foreach ($files as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            $values[$name] = self::loadFile($file, $env);
        }

        return new self($values, self::captureIncludedFiles($before, $directory));
    }

    public static function fromFile(string $path, ?Env $env = null): self
    {
        $before = array_flip(get_included_files());

        return new self(self::loadFile($path, $env), self::captureIncludedFiles($before, null));
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if ($key === '') {
            return $this->values;
        }

        $entry = $this->lookupCache[$key] ?? null;

        if ($entry === null) {
            $entry = $this->lookup($key);

            if (count($this->lookupCache) >= self::LOOKUP_CACHE_LIMIT) {
                $this->lookupCache = [];
            }

            $this->lookupCache[$key] = $entry;
        }

        return $entry['found'] ? $entry['value'] : $default;
    }

    public function has(string $key): bool
    {
        if ($key === '') {
            return $this->values !== [];
        }

        $entry = $this->lookupCache[$key] ?? null;

        if ($entry === null) {
            $entry = $this->lookup($key);

            if (count($this->lookupCache) >= self::LOOKUP_CACHE_LIMIT) {
                $this->lookupCache = [];
            }

            $this->lookupCache[$key] = $entry;
        }

        return $entry['found'];
    }

    /**
     * @return array{found: bool, value: mixed}
     */
    private function lookup(string $key): array
    {
        if (array_key_exists($key, $this->values)) {
            return ['found' => true, 'value' => $this->values[$key]];
        }

        $dot = strpos($key, '.');

        if ($dot === false) {
            return ['found' => false, 'value' => null];
        }

        $current = $this->values;
        $position = 0;

        while (true) {
            if (!is_array($current)) {
                return ['found' => false, 'value' => null];
            }

            if ($position > 0) {
                $remaining = substr($key, $position);

                if (array_key_exists($remaining, $current)) {
                    return ['found' => true, 'value' => $current[$remaining]];
                }
            }

            $dot = strpos($key, '.', $position);

            if ($dot === false) {
                $segment = $position === 0 ? $key : substr($key, $position);

                if (!array_key_exists($segment, $current)) {
                    return ['found' => false, 'value' => null];
                }

                return ['found' => true, 'value' => $current[$segment]];
            }

            $segment = substr($key, $position, $dot - $position);

            if (!array_key_exists($segment, $current)) {
                return ['found' => false, 'value' => null];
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
        $this->lookupCache = [];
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

        $env?->beginAccessTracking();

        try {
            $result = (static function (string $__path, ?Env $__env): mixed {
                $env = $__env;

                return require $__path;
            })($path, $env);
        } finally {
            $env?->endAccessTracking();
        }

        if (!is_array($result)) {
            throw new ConfigException(sprintf('Configuration file must return an array: %s', $path));
        }

        return $result;
    }

    /**
     * @param array<int|string, mixed> $before
     * @return list<string>
     */
    private static function captureIncludedFiles(array $before, ?string $configDirectory): array
    {
        $root = $configDirectory !== null ? realpath($configDirectory) : false;
        $included = [];

        foreach (get_included_files() as $file) {
            if (isset($before[$file])) {
                continue;
            }

            $real = realpath($file);

            if ($real === false || !is_file($real)) {
                continue;
            }

            if ($root !== false && ($real === $root || str_starts_with($real, $root . DIRECTORY_SEPARATOR))) {
                continue;
            }

            $included[$real] = true;
        }

        $paths = array_keys($included);
        sort($paths, SORT_STRING);

        return $paths;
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
