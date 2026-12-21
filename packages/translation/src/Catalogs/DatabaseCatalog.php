<?php

declare(strict_types=1);

namespace Renesans\Translation\Catalogs;

use Closure;
use Renesans\Translation\CatalogHelper;
use Renesans\Translation\CatalogInterface;
use Renesans\Translation\DatabaseCatalogInterface;
use Renesans\Translation\InvalidCatalogException;

final class DatabaseCatalog implements CatalogInterface
{
    /** @var array<string, array<string, mixed>|null> */
    private array $cache = [];

    private readonly ?DatabaseCatalogInterface $source;

    /** @var (Closure(string): mixed)|null */
    private readonly ?Closure $loader;

    /** @var list<string> */
    private readonly array $locales;

    /**
     * @param DatabaseCatalogInterface|callable $source Loader callable receives a locale and returns a message tree or null
     * @param list<string> $locales Locales exposed when a plain callable loader is used
     */
    public function __construct(DatabaseCatalogInterface|callable $source, array $locales = [])
    {
        if ($source instanceof DatabaseCatalogInterface) {
            $this->source = $source;
            $this->loader = null;
            $this->locales = $locales === [] ? $source->locales() : $locales;
        } else {
            $this->source = null;
            $this->loader = Closure::fromCallable($source);
            $this->locales = $locales;
        }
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
        return $this->locales;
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
        if (array_key_exists($locale, $this->cache)) {
            return $this->cache[$locale];
        }

        CatalogHelper::assertLocale($locale);

        if ($this->source !== null) {
            $raw = $this->source->load($locale);
        } else {
            $raw = $this->loader === null ? null : ($this->loader)($locale);
            if ($raw !== null && !is_array($raw)) {
                throw new InvalidCatalogException('Database catalog loader must return an array or null');
            }
        }

        if ($raw === null) {
            $this->cache[$locale] = null;

            return null;
        }

        $normalized = CatalogHelper::normalize($raw, $locale);
        $this->cache[$locale] = $normalized;

        return $normalized;
    }
}
