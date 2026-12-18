<?php

declare(strict_types=1);

namespace Renesans\Translation\Catalogs;

use Renesans\Translation\CatalogHelper;
use Renesans\Translation\CatalogInterface;
use Renesans\Translation\InvalidCatalogException;

final class ArrayCatalog implements CatalogInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $catalogs = [];

    /**
     * @param array<string, array<string, mixed>> $catalogs
     */
    public function __construct(array $catalogs = [])
    {
        foreach ($catalogs as $locale => $messages) {
            if ($locale === '') {
                throw new InvalidCatalogException('Locale name must be a non-empty string');
            }
            $this->catalogs[$locale] = CatalogHelper::normalize($messages, $locale);
        }
    }

    /**
     * @param array<string, mixed> $messages
     */
    public function set(string $locale, array $messages): void
    {
        if ($locale === '') {
            throw new InvalidCatalogException('Locale name must be a non-empty string');
        }
        $this->catalogs[$locale] = CatalogHelper::normalize($messages, $locale);
    }

    public function get(string $locale, string $key): ?string
    {
        $messages = $this->catalogs[$locale] ?? null;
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
        return array_keys($this->catalogs);
    }
}
