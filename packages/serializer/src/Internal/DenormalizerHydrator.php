<?php

declare(strict_types=1);

namespace Renesans\Serializer\Internal;

use Renesans\Serializer\Exception\MappingException;
use Throwable;

/**
 * Hydrates object instances from decoded arrays using property plans.
 *
 * @internal
 */
final class DenormalizerHydrator
{
    private ?DenormalizerValueConverter $converter = null;

    public function __construct(
        private readonly DenormalizerTypeResolver $types,
        private readonly DenormalizerMetadataFactory $metadata,
        private readonly bool $strict = false,
    ) {
    }

    private function converter(): DenormalizerValueConverter
    {
        return $this->converter ??= new DenormalizerValueConverter(
            $this->types,
            fn (array $data, string $class, bool $xml, string $path): object => $this->hydrate($data, $class, $xml, $path),
        );
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function hydrate(array $data, string $class, bool $xml, string $path): object
    {
        $metadata = $this->metadata->metadataFor($class, $path);
        $reflection = $metadata['reflection'];

        try {
            $object = $reflection->newInstanceWithoutConstructor();
        } catch (Throwable $exception) {
            throw new MappingException(
                sprintf('Unable to instantiate class "%s"%s: %s', $class, $this->at($path), $exception->getMessage()),
                0,
                $exception,
            );
        }

        $strict = $this->strict;
        /** @var array<string, true> $consumed */
        $consumed = [];

        if ($xml) {
            foreach ($metadata['properties'] as $plan) {
                $this->hydrateXmlProperty($object, $plan, $data, $strict, $consumed, $path);
            }
        } else {
            foreach ($metadata['properties'] as $plan) {
                $this->hydratePlainProperty($object, $plan, $data, $strict, $consumed, $path);
            }
        }

        if ($strict) {
            foreach (array_keys($data) as $key) {
                if (!array_key_exists($key, $consumed)) {
                    throw new MappingException(sprintf(
                        'Unknown field "%s"%s',
                        (string) $key,
                        $this->at($path),
                    ));
                }
            }
        }

        return $object;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param array<string, true> $consumed
     */
    private function hydrateXmlProperty(
        object $object,
        DenormalizerProperty $plan,
        array $data,
        bool $strict,
        array &$consumed,
        string $path,
    ): void {
        $propertyPath = $path === '' ? $plan->name : $path . '.' . $plan->name;
        $extracted = $this->extractXmlValue($plan, $data, $strict, $consumed);

        if (!$extracted['hasValue']) {
            return;
        }

        $this->applyValue($object, $plan, $extracted['value'], $propertyPath, true);
    }

    /**
     * @param array<array-key, mixed> $data
     * @param array<string, true> $consumed
     * @return array{hasValue: bool, value: mixed}
     */
    private function extractXmlValue(
        DenormalizerProperty $plan,
        array $data,
        bool $strict,
        array &$consumed,
    ): array {
        $hasValue = false;
        $value = null;
        $xmlAttributeKey = $plan->xmlAttributeKey;

        if ($xmlAttributeKey !== null) {
            if ($strict) {
                $consumed[$xmlAttributeKey] = true;
            }
            if (array_key_exists($xmlAttributeKey, $data)) {
                $hasValue = true;
                $value = $data[$xmlAttributeKey];
            }
        } elseif ($plan->xmlValue) {
            if ($strict) {
                $consumed['#text'] = true;
            }
            if (array_key_exists('#text', $data)) {
                $hasValue = true;
                $value = $data['#text'];
            }
        } elseif ($plan->xmlList !== null) {
            $xmlList = $plan->xmlList;
            if ($xmlList['wrapper'] !== null) {
                if ($strict) {
                    $consumed[$xmlList['wrapper']] = true;
                }
                $container = $data[$xmlList['wrapper']] ?? null;
                if (is_array($container) && array_key_exists($xmlList['item'], $container)) {
                    $hasValue = true;
                    $value = $this->normalizeXmlListValue($container[$xmlList['item']]);
                }
            } else {
                $key = $xmlList['item'];
                if ($strict) {
                    $consumed[$key] = true;
                }
                if (array_key_exists($key, $data)) {
                    $hasValue = true;
                    $value = $this->normalizeXmlListValue($data[$key]);
                }
            }
        } else {
            $key = $plan->key;
            if ($strict) {
                $consumed[$key] = true;
            }
            if (array_key_exists($key, $data)) {
                $hasValue = true;
                $value = $data[$key];
            }
        }

        return ['hasValue' => $hasValue, 'value' => $value];
    }

    /**
     * @param array<array-key, mixed> $data
     * @param array<string, true> $consumed
     */
    private function hydratePlainProperty(
        object $object,
        DenormalizerProperty $plan,
        array $data,
        bool $strict,
        array &$consumed,
        string $path,
    ): void {
        $key = $plan->key;

        if ($strict) {
            $consumed[$key] = true;
        }

        if (!array_key_exists($key, $data)) {
            return;
        }

        $propertyPath = $path === '' ? $plan->name : $path . '.' . $plan->name;
        $this->applyValue($object, $plan, $data[$key], $propertyPath, false);
    }

    private function applyValue(
        object $object,
        DenormalizerProperty $plan,
        mixed $value,
        string $propertyPath,
        bool $xml,
    ): void {
        if ($value === null) {
            if ($plan->allowsNull) {
                if ($plan->directAssign) {
                    $object->{$plan->name} = null;
                } else {
                    ($plan->setter)($object, null);
                }
            }

            return;
        }

        $kind = $plan->kind;

        if (
            ($kind === 'string' && is_string($value))
            || ($kind === 'int' && is_int($value))
            || ($kind === 'bool' && is_bool($value))
            || ($kind === 'float' && is_float($value) && is_finite($value))
            || $kind === 'mixed'
        ) {
            $this->assign($object, $plan, $value);

            return;
        }

        $converted = $this->converter()->convert($value, $plan, $propertyPath, $xml);
        $this->assign($object, $plan, $converted);
    }

    private function assign(object $object, DenormalizerProperty $plan, mixed $value): void
    {
        if ($plan->directAssign) {
            $object->{$plan->name} = $value;
        } else {
            ($plan->setter)($object, $value);
        }
    }

    /**
     * @return list<mixed>
     */
    private function normalizeXmlListValue(mixed $raw): array
    {
        if (is_array($raw) && array_is_list($raw)) {
            return $raw;
        }

        return [$raw];
    }

    private function at(string $path): string
    {
        return $path === '' ? '' : sprintf(' at "%s"', $path);
    }
}
