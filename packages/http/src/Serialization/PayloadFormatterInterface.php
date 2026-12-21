<?php

declare(strict_types=1);

namespace Renesans\Http\Serialization;

interface PayloadFormatterInterface
{
    /**
     * Canonical media type produced by this formatter, e.g. application/xml.
     */
    public function mediaType(): string;

    /**
     * @param callable(mixed, bool): mixed $normalize
     */
    public function format(mixed $value, callable $normalize): string;
}
