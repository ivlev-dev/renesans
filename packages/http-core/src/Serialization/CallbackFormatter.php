<?php

declare(strict_types=1);

namespace Renesans\Http\Serialization;

use Closure;
use InvalidArgumentException;

/**
 * Adapter for a custom serializer (for example an XML formatter built on
 * Renesans\Serializer\Normalizer + Renesans\Serializer\XmlEncoder).
 */
final class CallbackFormatter implements PayloadFormatterInterface
{
    private readonly Closure $callback;

    /**
     * @param callable(mixed, callable(mixed, bool): mixed): string $callback
     */
    public function __construct(
        private readonly string $mediaType,
        callable $callback,
    ) {
        if (\trim($this->mediaType) === '' || !\str_contains($this->mediaType, '/')) {
            throw new InvalidArgumentException('Formatter media type must be a valid media type');
        }

        $this->callback = $callback(...);
    }

    public function mediaType(): string
    {
        return $this->mediaType;
    }

    public function format(mixed $value, callable $normalize): string
    {
        return ($this->callback)($value, $normalize);
    }
}
