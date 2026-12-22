<?php

declare(strict_types=1);

namespace Renesans\Serializer\Internal;

use BackedEnum;
use ReflectionEnum;
use Renesans\Serializer\Exception\MappingException;
use TypeError;
use UnitEnum;
use ValueError;

/**
 * Converts raw values to backed enum cases.
 *
 * @internal
 */
final class DenormalizerEnumConverter
{
    /** @var array<string, string|null> */
    private array $enumBacking = [];

    public function __construct(private readonly DenormalizerScalarConverter $scalars)
    {
    }

    /**
     * @param class-string<UnitEnum> $enumClass
     */
    public function convert(mixed $value, string $enumClass, string $path): UnitEnum
    {
        if ($value instanceof $enumClass) {
            return $value;
        }

        if (!array_key_exists($enumClass, $this->enumBacking)) {
            $reflection = new ReflectionEnum($enumClass);
            if (!$reflection->isBacked()) {
                $this->enumBacking[$enumClass] = null;
            } else {
                $backingType = $reflection->getBackingType();
                $this->enumBacking[$enumClass] = $backingType->getName();
            }
        }

        $backingName = $this->enumBacking[$enumClass];

        if ($backingName === null) {
            throw new MappingException(sprintf(
                'Value at "%s" must be an instance of enum %s',
                $path,
                $enumClass,
            ));
        }

        if ($backingName === 'int') {
            $raw = $this->scalars->convertInt($value, $path);
        } elseif ($backingName === 'string') {
            $raw = $this->scalars->convertString($value, $path);
        } else {
            throw new MappingException(sprintf('Enum "%s" at "%s" has unsupported backing type', $enumClass, $path));
        }

        if (!is_subclass_of($enumClass, BackedEnum::class)) {
            throw new MappingException(sprintf('Enum "%s" at "%s" is not backed', $enumClass, $path));
        }

        try {
            $case = $enumClass::from($raw);
        } catch (ValueError|TypeError $exception) {
            throw new MappingException(
                sprintf(
                    'Value "%s" at "%s" is not a valid backing value for enum %s',
                    (string) $raw,
                    $path,
                    $enumClass,
                ),
                0,
                $exception,
            );
        }

        return $case;
    }
}
