<?php

declare(strict_types=1);

namespace Renesans\Translation;

/**
 * Optional source for database-backed translation catalogs.
 *
 * Implementations load a locale message tree from any storage without coupling
 * this package to a database client. Tables can store flat dotted keys or
 * nested arrays.
 */
interface DatabaseCatalogInterface
{
    /**
     * @return array<string, mixed>|null Message tree for the locale, or null when absent
     */
    public function load(string $locale): ?array;

    /**
     * @return list<string>
     */
    public function locales(): array;
}
