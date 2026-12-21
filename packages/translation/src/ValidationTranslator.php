<?php

declare(strict_types=1);

namespace Renesans\Translation;

use InvalidArgumentException;

/**
 * Callable adapter for Renesans\Validation\Validator message localization.
 *
 * Keys passed by the validator already include the "validation." prefix, but
 * short keys are accepted as well. Missing keys return null so validation can
 * fall back to its built-in messages.
 */
final readonly class ValidationTranslator
{
    public function __construct(
        private Translator $translator,
        private string $prefix = 'validation.',
    ) {
        if ($prefix === '') {
            throw new InvalidArgumentException('Translation prefix must not be empty');
        }
    }

    /**
     * @param array<string, mixed> $replace
     */
    public function __invoke(string $key, array $replace = []): ?string
    {
        $fullKey = $this->fullKey($key);

        if (!$this->translator->has($fullKey)) {
            return null;
        }

        return $this->translator->translate($fullKey, $replace);
    }

    /**
     * @param array<string, mixed> $replace
     */
    public function translate(string $key, array $replace = []): ?string
    {
        return $this->__invoke($key, $replace);
    }

    /**
     * @param array<string, mixed> $replace
     */
    public function translateChoice(string $key, int|float $number, array $replace = []): ?string
    {
        $fullKey = $this->fullKey($key);

        if (!$this->translator->has($fullKey)) {
            return null;
        }

        return $this->translator->translateChoice($fullKey, $number, $replace);
    }

    private function fullKey(string $key): string
    {
        return str_starts_with($key, $this->prefix) ? $key : $this->prefix . $key;
    }
}
