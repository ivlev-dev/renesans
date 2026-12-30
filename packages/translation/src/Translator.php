<?php

declare(strict_types=1);

namespace Renesans\Translation;

use Stringable;
use WeakMap;

final class Translator
{
    private string $locale;

    private ?string $fallbackLocale;

    /**
     * @var array<string, list<array{0: string, 1: string|null, 2: string}>>
     */
    private array $templates = [];

    /**
     * Per-coroutine locale overrides. WeakMap keys release automatically with coroutine objects.
     *
     * @var WeakMap<object, string>|null
     */
    private ?WeakMap $coroutineLocales = null;

    /** @var list<string> */
    private array $localeScopeStack = [];

    private static ?bool $coroutineAvailable = null;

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
        $coroutine = self::currentCoroutine();

        if ($coroutine !== null) {
            if ($this->coroutineLocales !== null && isset($this->coroutineLocales[$coroutine])) {
                return $this->coroutineLocales[$coroutine];
            }

            return $this->locale;
        }

        if ($this->localeScopeStack !== []) {
            return $this->localeScopeStack[array_key_last($this->localeScopeStack)];
        }

        return $this->locale;
    }

    /**
     * Returns the globally configured base locale, ignoring request/coroutine scopes.
     */
    public function getBaseLocale(): string
    {
        return $this->locale;
    }

    public function setLocale(string $locale): void
    {
        CatalogHelper::assertLocale($locale);

        $coroutine = self::currentCoroutine();
        if ($coroutine !== null) {
            $this->coroutineLocales ??= new WeakMap();
            $this->coroutineLocales[$coroutine] = $locale;

            return;
        }

        if ($this->localeScopeStack !== []) {
            array_pop($this->localeScopeStack);
            $this->localeScopeStack[] = $locale;

            return;
        }

        $this->locale = $locale;
    }

    /**
     * Returns an independent copy with a different base locale.
     */
    public function withLocale(string $locale): self
    {
        CatalogHelper::assertLocale($locale);

        $clone = clone $this;
        $clone->locale = $locale;
        $clone->coroutineLocales = null;
        $clone->localeScopeStack = [];

        return $clone;
    }

    /**
     * Runs a callback with an isolated locale override for the current request/coroutine.
     *
     * Inside a coroutine the override is keyed by the current Coroutine object (when
     * renesans/coroutine is installed); otherwise a scoped stack is used. The previous
     * locale is always restored, including when the callback throws.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function runWithLocale(string $locale, callable $callback): mixed
    {
        CatalogHelper::assertLocale($locale);

        $coroutine = self::currentCoroutine();
        if ($coroutine !== null) {
            $this->coroutineLocales ??= new WeakMap();

            if (isset($this->coroutineLocales[$coroutine])) {
                $previous = $this->coroutineLocales[$coroutine];
                $this->coroutineLocales[$coroutine] = $locale;

                try {
                    return $callback();
                } finally {
                    $this->coroutineLocales[$coroutine] = $previous;
                }
            }

            $this->coroutineLocales[$coroutine] = $locale;

            try {
                return $callback();
            } finally {
                unset($this->coroutineLocales[$coroutine]);
            }
        }

        $this->localeScopeStack[] = $locale;

        try {
            return $callback();
        } finally {
            array_pop($this->localeScopeStack);
        }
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

        $effectiveLocale = $locale ?? $this->getLocale();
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
        $locale ??= $this->getLocale();
        $value = $this->catalog->get($locale, $key);
        if ($value !== null) {
            return $value;
        }

        if ($this->fallbackLocale !== null && $this->fallbackLocale !== $locale) {
            return $this->catalog->get($this->fallbackLocale, $key);
        }

        return null;
    }

    private static function currentCoroutine(): ?object
    {
        self::$coroutineAvailable ??= class_exists(\Renesans\Coroutine\Coroutine::class);

        if (!self::$coroutineAvailable) {
            return null;
        }

        $coroutine = \Renesans\Coroutine\Coroutine::getCurrent();

        return is_object($coroutine) ? $coroutine : null;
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
