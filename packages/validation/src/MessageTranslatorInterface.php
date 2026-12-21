<?php

declare(strict_types=1);

namespace Renesans\Validation;

interface MessageTranslatorInterface
{
    /**
     * Translate a validation message key.
     *
     * Returns null when the key is not available in the catalog.
     *
     * @param array<string, mixed> $replace
     */
    public function translate(string $key, array $replace = []): ?string;
}
