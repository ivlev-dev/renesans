<?php

declare(strict_types=1);

namespace Renesans\Serializer\Internal;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use ReflectionProperty;
use Renesans\Serializer\Attribute\DateTimeFormat;
use Renesans\Serializer\Exception\MappingException;
use Throwable;

/**
 * Converts raw string or DateTimeInterface values to PHP date/time objects.
 *
 * @internal
 */
final class DenormalizerDateTimeConverter
{
    public function __construct(private readonly DenormalizerTypeResolver $types)
    {
    }

    public function convert(
        mixed $value,
        string $targetName,
        string $path,
        ?ReflectionProperty $property,
    ): DateTimeInterface {
        $targetClass = $this->types->resolveDateTimeClass($targetName);
        $format = $property !== null ? $this->attribute($property, DateTimeFormat::class)?->format : null;

        return $this->convertPrepared($value, $targetClass, $path, $format);
    }

    /**
     * @param class-string<DateTime>|class-string<DateTimeImmutable> $targetClass
     */
    public function convertPrepared(
        mixed $value,
        string $targetClass,
        string $path,
        ?string $format,
    ): DateTimeInterface {
        if ($value instanceof DateTimeInterface) {
            if ($value instanceof $targetClass) {
                return $value;
            }

            if ($targetClass === DateTime::class || is_a($targetClass, DateTime::class, true)) {
                if ($targetClass !== DateTime::class) {
                    throw new MappingException(sprintf(
                        'Value at "%s" cannot be converted to %s',
                        $path,
                        $targetClass,
                    ));
                }

                return DateTime::createFromInterface($value);
            }

            if ($targetClass === DateTimeImmutable::class) {
                return DateTimeImmutable::createFromInterface($value);
            }

            throw new MappingException(sprintf(
                'Value at "%s" cannot be converted to %s',
                $path,
                $targetClass,
            ));
        }

        if (!is_string($value)) {
            throw new MappingException(sprintf(
                'Value at "%s" must be a date string to map to %s, got %s',
                $path,
                $targetClass,
                get_debug_type($value),
            ));
        }

        if ($format !== null) {
            $parsed = $targetClass::createFromFormat($format, $value);
            $errors = DateTimeImmutable::getLastErrors();

            if (
                $parsed === false
                || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            ) {
                throw new MappingException(sprintf(
                    'Value at "%s" does not match date format "%s"',
                    $path,
                    $format,
                ));
            }

            if ($parsed->format($format) !== $value) {
                throw new MappingException(sprintf(
                    'Value at "%s" does not match date format "%s"',
                    $path,
                    $format,
                ));
            }

            return $parsed;
        }

        try {
            return new $targetClass($value);
        } catch (Throwable $exception) {
            throw new MappingException(
                sprintf('Unable to parse date value at "%s": %s', $path, $exception->getMessage()),
                0,
                $exception,
            );
        }
    }

    /**
     * @template T of object
     * @param class-string<T> $attributeClass
     * @return T|null
     */
    private function attribute(ReflectionProperty $property, string $attributeClass): ?object
    {
        $attributes = $property->getAttributes($attributeClass);

        if ($attributes === []) {
            return null;
        }

        return $attributes[0]->newInstance();
    }
}
