<?php

declare(strict_types=1);

namespace Renesans\Translation\Catalogs;

use JsonException;
use Renesans\Translation\CatalogHelper;
use Renesans\Translation\CatalogInterface;
use Renesans\Translation\InvalidCatalogException;

final class JsonFileCatalog implements CatalogInterface
{
    /** @var array<string, array<string, mixed>|false> */
    private array $cache = [];

    public function __construct(private readonly string $root)
    {
    }

    public function get(string $locale, string $key): ?string
    {
        $messages = $this->load($locale);
        if ($messages === null) {
            return null;
        }

        return CatalogHelper::lookup($messages, $key);
    }

    public function has(string $locale, string $key): bool
    {
        return $this->get($locale, $key) !== null;
    }

    public function locales(): array
    {
        if (!is_dir($this->root)) {
            return [];
        }

        $files = glob(rtrim($this->root, '/\\') . '/*.json');
        if ($files === false) {
            return [];
        }

        $locales = [];
        foreach ($files as $file) {
            $locale = basename($file, '.json');
            if (preg_match('/\A[A-Za-z0-9_-]+\z/', $locale) === 1) {
                $locales[] = $locale;
            }
        }
        sort($locales);

        return $locales;
    }

    public function clear(): void
    {
        $this->cache = [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function load(string $locale): ?array
    {
        if (isset($this->cache[$locale])) {
            $cached = $this->cache[$locale];

            return $cached === false ? null : $cached;
        }

        if (preg_match('/\A[A-Za-z0-9_-]+\z/', $locale) !== 1) {
            $this->cache[$locale] = false;

            return null;
        }

        $path = rtrim($this->root, '/\\') . '/' . $locale . '.json';
        if (!is_file($path)) {
            $this->cache[$locale] = false;

            return null;
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new InvalidCatalogException('Unable to read catalog file: ' . $path);
        }

        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidCatalogException('Invalid JSON in catalog file: ' . $path, 0, $exception);
        }

        if (!is_array($decoded)) {
            throw new InvalidCatalogException('Catalog file must contain a JSON object: ' . $path);
        }

        $normalized = CatalogHelper::normalize($decoded, $locale);
        $this->cache[$locale] = $normalized;

        return $normalized;
    }
}
