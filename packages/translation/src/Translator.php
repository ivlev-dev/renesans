<?php

declare(strict_types=1);

namespace Renesans\Translation;

use Stringable;

final class Translator
{
    private string $locale;

    private ?string $fallbackLocale;

    /**
     * @var array<string, list<array{0: string, 1: string|null, 2: string}>>
     */
    private array $templates = [];

    public function __construct(
        private readonly CatalogInterface $catalog,
        string $locale = 'en',
        ?string $fallbackLocale = null,
    ) {
        $this->setLocale($locale);
        $this->setFallbackLocale($fallbackLocale);
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function setLocale(string $locale): void
    {
        CatalogHelper::assertLocale($locale);
        $this->locale = $locale;
    }

    public function getFallbackLocale(): ?string
    {
        return $this->fallbackLocale;
    }

    public function setFallbackLocale(?string $fallbackLocale): void
    {
        if ($fallbackLocale !== null) {
            CatalogHelper::assertLocale($fallbackLocale);
        }
        $this->fallbackLocale = $fallbackLocale;
    }

    /**
     * @return list<string>
     */
    public function availableLocales(): array
    {
        return $this->catalog->locales();
    }

    /**
     * @param array<string, mixed> $replace
     */
    public function translate(string $key, array $replace = [], ?string $locale = null): string
    {
        $raw = $this->resolve($key, $locale);
        if ($raw === null) {
            return $key;
        }

        return $this->replacePlaceholders($raw, $replace);
    }

    public function has(string $key, ?string $locale = null): bool
    {
        return $this->resolve($key, $locale) !== null;
    }

    /**
     * @param array<string, mixed> $replace
     */
    public function translateChoice(
        string $key,
        int|float $number,
        array $replace = [],
        ?string $locale = null,
    ): string {
        $raw = $this->resolve($key, $locale);
        if ($raw === null) {
            return $key;
        }

        $effectiveLocale = $locale ?? $this->locale;
        $selected = ChoiceSelector::select($raw, $number, $effectiveLocale);
        $replace['count'] = $number;

        return $this->replacePlaceholders($selected, $replace);
    }

    /**
     * @param array<string, mixed> $replace
     */
    public function transChoice(
        string $key,
        int|float $number,
        array $replace = [],
        ?string $locale = null,
    ): string {
        return $this->translateChoice($key, $number, $replace, $locale);
    }

    private function resolve(string $key, ?string $locale): ?string
    {
        $locale ??= $this->locale;
        $value = $this->catalog->get($locale, $key);
        if ($value !== null) {
            return $value;
        }

        if ($this->fallbackLocale !== null && $this->fallbackLocale !== $locale) {
            return $this->catalog->get($this->fallbackLocale, $key);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $replace
     */
    private function replacePlaceholders(string $text, array $replace): string
    {
        if ($replace === []) {
            return $text;
        }

        if (isset($this->templates[$text])) {
            $tokens = $this->templates[$text];
        } else {
            if (count($this->templates) >= 2048) {
                $this->templates = [];
            }

            $tokens = self::compileTemplate($text);
            $this->templates[$text] = $tokens;
        }

        $result = '';

        foreach ($tokens as [$literal, $name, $original]) {
            $result .= $literal;

            if ($name === null) {
                continue;
            }

            if (!array_key_exists($name, $replace)) {
                $result .= $original;
                continue;
            }

            $value = $replace[$name];

            if ($value === null) {
                continue;
            }

            if (is_bool($value)) {
                if ($value) {
                    $result .= '1';
                }
                continue;
            }

            if (is_scalar($value) || $value instanceof Stringable) {
                $result .= (string) $value;
                continue;
            }

            throw new TranslationException('Unsupported placeholder value for "' . $name . '"');
        }

        return $result;
    }

    /**
     * @return list<array{0: string, 1: string|null, 2: string}>
     */
    private static function compileTemplate(string $text): array
    {
        preg_match_all(
            '/\{([A-Za-z_][A-Za-z0-9_.-]*)\}|:([A-Za-z_][A-Za-z0-9_]*)/',
            $text,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
        );

        $tokens = [];
        $offset = 0;

        foreach ($matches as $match) {
            $full = $match[0][0];
            $position = $match[0][1];
            $braced = $match[1][0] ?? '';
            $name = $braced !== '' ? $braced : ($match[2][0] ?? '');

            $tokens[] = [substr($text, $offset, $position - $offset), $name, $full];
            $offset = $position + strlen($full);
        }

        $tokens[] = [substr($text, $offset), null, ''];

        return $tokens;
    }
}
