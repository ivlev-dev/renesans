<?php

declare(strict_types=1);

namespace Renesans\Translation\Catalogs;

use Renesans\Translation\CatalogHelper;
use Renesans\Translation\CatalogInterface;
use Renesans\Translation\InvalidCatalogException;

final class PhpFileCatalog implements CatalogInterface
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

        $files = glob(rtrim($this->root, '/\\') . '/*.php');
        if ($files === false) {
            return [];
        }

        $locales = [];
        foreach ($files as $file) {
            $locale = basename($file, '.php');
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

        $path = rtrim($this->root, '/\\') . '/' . $locale . '.php';
        if (!is_file($path)) {
            $this->cache[$locale] = false;

            return null;
        }

        $loader = static fn (string $file): mixed => require $file;
        $decoded = $loader($path);
        if (!is_array($decoded)) {
            throw new InvalidCatalogException('PHP catalog file must return an array: ' . $path);
        }

        $normalized = CatalogHelper::normalize($decoded, $locale);
        $this->cache[$locale] = $normalized;

        return $normalized;
    }
}
