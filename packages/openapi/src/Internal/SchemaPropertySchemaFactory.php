<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Internal;

use BackedEnum;
use Renesans\OpenApi\Attribute\ApiExample;
use Renesans\OpenApi\Attribute\ApiHide;
use Renesans\OpenApi\Attribute\ApiProperty;
use Renesans\Reflection\PropertyMetadata;
use Renesans\Serializer\Attribute\DateTimeFormat;
use Renesans\Serializer\Attribute\Ignore;
use Renesans\Serializer\Attribute\SerializedName;
use Renesans\Validation\Attribute\NotBlank;
use Renesans\Validation\Attribute\Required;
use Renesans\Validation\ConstraintInterface;

/**
 * Builds property schemas, names, defaults and required flags.
 *
 * @internal
 */
final class SchemaPropertySchemaFactory
{
    /** @var array<string, array{name: string, schema: array<string, mixed>, required: bool}> */
    private static array $propertyResultCache = [];

    /**
     * @var array<string, array{apiProperty: ApiProperty|null, apiExample: ApiExample|null, serializedName: string|null, dateTimeFormat: DateTimeFormat|null, constraints: list<ConstraintInterface>, hasRequired: bool, hasNotBlank: bool, docType: string|null, defaultValueOk: bool, defaultValue: mixed}|false>
     */
    private static array $propertyBlueprintCache = [];

    public function __construct(
        private readonly SchemaTypeMetadataResolver $types,
        private readonly SchemaDocTypeResolver $docs,
        private readonly SchemaConstraintsApplier $constraints,
        private readonly SchemaDocTypeParser $parser,
        private readonly SchemaIssueReporter $issues,
    ) {
    }

    /**
     * @return array{name: string, schema: array<string, mixed>, required: bool}|null
     */
    public function buildProperty(PropertyMetadata $property): ?array
    {
        $key = $property->declaringClass . "\0" . $property->name;
        $blueprint = self::$propertyBlueprintCache[$key] ?? false;

        if ($blueprint === false) {
            $blueprint = $this->createPropertyBlueprint($property);
            self::$propertyBlueprintCache[$key] = $blueprint;
        }

        if ($blueprint === false) {
            return null;
        }

        $cachedResult = self::$propertyResultCache[$key] ?? null;

        if ($cachedResult !== null) {
            return $cachedResult;
        }

        $diagnosticsBefore = $this->issues->count();
        $apiProperty = $blueprint['apiProperty'];
        $apiExample = $blueprint['apiExample'];
        $serializedName = $blueprint['serializedName'];
        $dateTimeFormat = $blueprint['dateTimeFormat'];
        $constraints = $blueprint['constraints'];
        $hasRequired = $blueprint['hasRequired'];
        $hasNotBlank = $blueprint['hasNotBlank'];
        $docType = $blueprint['docType'];
        $contextClass = $property->declaringClass;
        $schema = $property->type !== null
            ? $this->types->schemaForTypeMetadata($property->type, $docType, $contextClass)
            : ($docType !== null ? $this->docs->resolveDocExpression($docType, $contextClass) : []);

        if ($dateTimeFormat !== null) {
            $schema = $this->constraints->applyDateTimeFormat($schema, $dateTimeFormat->format);
        }

        $schema = $this->constraints->apply($schema, $constraints);

        $nullable = $property->type !== null ? $property->type->allowsNull : false;

        if ($apiProperty !== null) {
            if ($apiProperty->type !== null) {
                $schema['type'] = $apiProperty->type;
            }

            if ($apiProperty->format !== null) {
                $schema['format'] = $apiProperty->format;
            }

            if ($apiProperty->description !== null) {
                $schema['description'] = $apiProperty->description;
            }

            if ($apiProperty->example !== null) {
                $schema['example'] = $apiProperty->example;
            } elseif ($apiExample !== null && $apiExample->value !== null) {
                $schema['example'] = $apiExample->value;
            }

            if ($apiProperty->default !== null) {
                $schema['default'] = $apiProperty->default;
            }

            if ($apiProperty->enum !== null) {
                $schema['enum'] = $apiProperty->enum;
            }

            if ($apiProperty->readOnly !== null) {
                $schema['readOnly'] = $apiProperty->readOnly;
            }

            if ($apiProperty->writeOnly !== null) {
                $schema['writeOnly'] = $apiProperty->writeOnly;
            }

            if ($apiProperty->deprecated !== null) {
                $schema['deprecated'] = $apiProperty->deprecated;
            }

            if ($apiProperty->nullable !== null) {
                $nullable = $apiProperty->nullable;
            }
        } elseif ($apiExample !== null && $apiExample->value !== null) {
            $schema['example'] = $apiExample->value;
        }

        if ($apiProperty === null || $apiProperty->default === null) {
            if ($blueprint['defaultValueOk'] && $blueprint['defaultValue'] !== null) {
                $schema['default'] = $blueprint['defaultValue'];
            }
        }

        if ($nullable) {
            $schema = $this->constraints->applyNullable($schema);
        } elseif ($apiProperty !== null && $apiProperty->nullable === false) {
            unset($schema['nullable']);
        }

        $required = $hasRequired || $hasNotBlank;

        if (!$required && $apiProperty === null) {
            $required = $property->type !== null
                && !$nullable
                && !$property->hasDefaultValue;
        }

        if ($apiProperty !== null && $apiProperty->required !== null) {
            $required = $apiProperty->required;
        }

        $name = $serializedName ?? $property->name;

        if ($apiProperty !== null && $apiProperty->name !== null) {
            $name = $apiProperty->name;
        }

        $result = [
            'name' => $name,
            'schema' => $schema,
            'required' => $required,
        ];

        if (
            $this->issues->count() === $diagnosticsBefore
            && $schema !== []
            && !SchemaArrayUtil::containsRef($schema)
        ) {
            self::$propertyResultCache[$key] = $result;
        }

        return $result;
    }

    /**
     * @return array{apiProperty: ApiProperty|null, apiExample: ApiExample|null, serializedName: string|null, dateTimeFormat: DateTimeFormat|null, constraints: list<ConstraintInterface>, hasRequired: bool, hasNotBlank: bool, docType: string|null, defaultValueOk: bool, defaultValue: mixed}|false
     */
    private function createPropertyBlueprint(PropertyMetadata $property): array|false
    {
        $apiProperty = null;
        $apiExample = null;
        $serializedName = null;
        $dateTimeFormat = null;
        $constraints = [];
        $hasRequired = false;
        $hasNotBlank = false;

        foreach ($property->attributes as $attributeMetadata) {
            $attribute = SchemaAttributeReader::instantiate($attributeMetadata);

            if ($attribute === null) {
                continue;
            }

            if ($attribute instanceof ApiHide || $attribute instanceof Ignore) {
                return false;
            }

            if ($attribute instanceof ApiProperty) {
                $apiProperty = $attribute;
            } elseif ($attribute instanceof ApiExample) {
                $apiExample = $attribute;
            } elseif ($attribute instanceof SerializedName) {
                $serializedName = $attribute->name;
            } elseif ($attribute instanceof DateTimeFormat) {
                $dateTimeFormat = $attribute;
            } elseif ($attribute instanceof Required) {
                $hasRequired = true;
                $constraints[] = $attribute;
            } elseif ($attribute instanceof NotBlank) {
                $hasNotBlank = true;
                $constraints[] = $attribute;
            } elseif ($attribute instanceof ConstraintInterface) {
                $constraints[] = $attribute;
            }
        }

        $defaultValueOk = false;
        $defaultValue = null;

        if ($property->hasDefaultValue) {
            $normalized = $this->normalizeValue($property->defaultValue);
            $defaultValueOk = $normalized['ok'];
            $defaultValue = $normalized['value'];
        }

        return [
            'apiProperty' => $apiProperty,
            'apiExample' => $apiExample,
            'serializedName' => $serializedName,
            'dateTimeFormat' => $dateTimeFormat,
            'constraints' => $constraints,
            'hasRequired' => $hasRequired,
            'hasNotBlank' => $hasNotBlank,
            'docType' => $this->parser->propertyDocType($property),
            'defaultValueOk' => $defaultValueOk,
            'defaultValue' => $defaultValue,
        ];
    }

    /**
     * @return array{ok: bool, value: mixed}
     */
    private function normalizeValue(mixed $value): array
    {
        if ($value instanceof BackedEnum) {
            return ['ok' => true, 'value' => $value->value];
        }

        if (is_scalar($value) || $value === null) {
            return ['ok' => true, 'value' => $value];
        }

        if (is_array($value)) {
            $result = [];

            foreach ($value as $key => $item) {
                $normalized = $this->normalizeValue($item);

                if (!$normalized['ok']) {
                    return ['ok' => false, 'value' => null];
                }

                $result[$key] = $normalized['value'];
            }

            return ['ok' => true, 'value' => $result];
        }

        return ['ok' => false, 'value' => null];
    }
}
