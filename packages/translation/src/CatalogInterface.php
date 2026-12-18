<?php

declare(strict_types=1);

namespace Renesans\Translation;

interface CatalogInterface
{
    public function get(string $locale, string $key): ?string;

    public function has(string $locale, string $key): bool;

    /**
     * @return list<string>
     */
    public function locales(): array;
}
