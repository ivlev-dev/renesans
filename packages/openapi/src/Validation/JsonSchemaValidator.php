<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Validation;

use DateTimeImmutable;
use Exception;
use JsonSerializable;
use Renesans\OpenApi\Internal\Reference;

/**
 * Minimal JSON Schema / OpenAPI 3.1 schema validator used at runtime.
 *
 * Supports local $ref resolution, type (including type arrays and nullable),
 * string/number/array/object constraints, enum/const and oneOf/anyOf/allOf/not.
 */
final class JsonSchemaValidator
{
    private const int REGEX_CACHE_LIMIT = 512;

    /** @var array<string, string> */
    private static array $regexCache = [];

    private static function quietIntOrFalse(callable $operation): int|false
    {
        \set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return \is_int($result) ? $result : false;
        } finally {
            \restore_error_handler();
        }
    }

    /**
     * @param array<string, mixed> $document
     */
    public function __construct(
        private readonly array $document,
    ) {
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function resolveSchema(array $schema): array
    {
        return Reference::resolveArray($this->document, $schema);
    }

    /**
     * Returns the declared JSON types, resolving $ref and flattening type arrays.
     *
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    public function types(array $schema): array
    {
        $resolved = $this->resolveSchema($schema);

        return self::extractTypes($resolved);
    }

    /**
     * @param array<string, mixed> $schema
     */
    public function isNullable(array $schema): bool
    {
        $resolved = $this->resolveSchema($schema);

        if (($resolved['nullable'] ?? false) === true) {
            return true;
        }

        return in_array('null', self::extractTypes($resolved), true);
    }

    /**
     * @param array<string, mixed> $schema
     * @return list<ValidationError>
     */
    public function validate(
        mixed $value,
        array $schema,
        string $pointer = '',
        string $field = '',
    ): array {
        $errors = [];
        $this->validateNode(
            self::normalize($value),
            $schema,
            $pointer,
            $field,
            [],
            $errors,
        );

        return $errors;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, true> $activeRefs
     * @param list<ValidationError> $errors
     */
    private function validateNode(
        mixed $value,
        array $schema,
        string $pointer,
        string $field,
        array $activeRefs,
        array &$errors,
    ): void {
        $ref = $schema['$ref'] ?? null;

        if (is_string($ref)) {
            if (!str_starts_with($ref, '#/')) {
                $errors[] = $this->error($pointer, $field, 'Unsupported external $ref "' . $ref . '"');
                return;
            }

            $refKey = $ref . '|' . $pointer;

            if (isset($activeRefs[$refKey])) {
                $errors[] = $this->error($pointer, $field, 'Circular $ref "' . $ref . '"');
                return;
            }

            $resolved = Reference::resolvePointer($this->document, $ref);

            if (!is_array($resolved)) {
                $errors[] = $this->error($pointer, $field, 'Unresolved $ref "' . $ref . '"');
                return;
            }

            /** @var array<string, mixed> $resolvedArray */
            $resolvedArray = $resolved;
            $siblings = $schema;
            unset($siblings['$ref']);

            if ($siblings !== []) {
                $resolvedArray = array_replace($resolvedArray, $siblings);
            }

            $activeRefs[$refKey] = true;
            $this->validateNode($value, $resolvedArray, $pointer, $field, $activeRefs, $errors);

            return;
        }

        if ($value === null && ($schema['nullable'] ?? false) === true) {
            return;
        }

        $types = self::extractTypes($schema);
        $typeMatched = true;

        if ($types !== []) {
            if (!$this->matchesAnyType($value, $types)) {
                $typeMatched = false;
                $errors[] = $this->error(
                    $pointer,
                    $field,
                    'Expected type ' . implode('|', $types) . ', got ' . self::describeType($value),
                );
            }
        }

        if (array_key_exists('enum', $schema) && is_array($schema['enum'])) {
            $found = false;

            foreach ($schema['enum'] as $candidate) {
                if (self::jsonEquals($value, $candidate)) {
                    $found = true;
                    break;
                }
            }

            if (!$found) {
                $errors[] = $this->error(
                    $pointer,
                    $field,
                    'Value is not one of the allowed enum values',
                );
            }
        }

        if (array_key_exists('const', $schema) && !self::jsonEquals($value, $schema['const'])) {
            $errors[] = $this->error($pointer, $field, 'Value does not match the expected const value');
        }

        if ($typeMatched) {
            if (is_string($value) && ($types === [] || in_array('string', $types, true))) {
                $this->validateString($value, $schema, $pointer, $field, $errors);
            }

            if (is_int($value) || is_float($value)) {
                if ($types === [] || in_array('number', $types, true) || in_array('integer', $types, true)) {
                    $this->validateNumber($value, $schema, $pointer, $field, $errors);
                }
            }

            if (is_array($value)) {
                $allowsObject = $types === [] || in_array('object', $types, true);
                $isObjectLike = $value === [] || !array_is_list($value);

                if ($allowsObject && $isObjectLike && $this->hasObjectKeywords($schema)) {
                    $this->validateObject($value, $schema, $pointer, $field, $activeRefs, $errors);
                }

                $allowsArray = $types === [] || in_array('array', $types, true);
                $isArrayLike = array_is_list($value);

                if ($allowsArray && $isArrayLike && $this->hasArrayKeywords($schema)) {
                    $this->validateArray($value, $schema, $pointer, $field, $activeRefs, $errors);
                }
            }
        }

        $this->validateCombinators($value, $schema, $pointer, $field, $activeRefs, $errors);
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<ValidationError> $errors
     */
    private function validateString(
        string $value,
        array $schema,
        string $pointer,
        string $field,
        array &$errors,
    ): void {
        $length = self::stringLength($value);

        if (isset($schema['minLength']) && is_int($schema['minLength']) && $length < $schema['minLength']) {
            $errors[] = $this->error(
                $pointer,
                $field,
                'String length must be at least ' . $schema['minLength'],
            );
        }

        if (isset($schema['maxLength']) && is_int($schema['maxLength']) && $length > $schema['maxLength']) {
            $errors[] = $this->error(
                $pointer,
                $field,
                'String length must be at most ' . $schema['maxLength'],
            );
        }

        $pattern = $schema['pattern'] ?? null;

        if (is_string($pattern) && $pattern !== '') {
            $regex = self::$regexCache[$pattern] ?? null;

            if ($regex === null) {
                if (count(self::$regexCache) >= self::REGEX_CACHE_LIMIT) {
                    self::$regexCache = [];
                }

                $regex = '~' . str_replace('~', '\\~', $pattern) . '~u';
                self::$regexCache[$pattern] = $regex;
            }

            $matched = self::quietIntOrFalse(static fn (): int|false => preg_match($regex, $value));

            if ($matched !== 1) {
                $errors[] = $this->error(
                    $pointer,
                    $field,
                    $matched === false
                        ? 'String cannot be validated against pattern "' . $pattern . '"'
                        : 'String does not match pattern "' . $pattern . '"',
                );
            }
        }

        $format = $schema['format'] ?? null;

        if (is_string($format)) {
            $valid = self::matchesFormat($format, $value);

            if ($valid === false) {
                $errors[] = $this->error(
                    $pointer,
                    $field,
                    'String does not match format "' . $format . '"',
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<ValidationError> $errors
     */
    private function validateNumber(
        int|float $value,
        array $schema,
        string $pointer,
        string $field,
        array &$errors,
    ): void {
        $minimum = $schema['minimum'] ?? null;

        if ((is_int($minimum) || is_float($minimum)) && $value < $minimum) {
            $errors[] = $this->error($pointer, $field, 'Value must be greater than or equal to ' . $minimum);
        }

        $maximum = $schema['maximum'] ?? null;

        if ((is_int($maximum) || is_float($maximum)) && $value > $maximum) {
            $errors[] = $this->error($pointer, $field, 'Value must be less than or equal to ' . $maximum);
        }

        $exclusiveMinimum = $schema['exclusiveMinimum'] ?? null;

        if (is_bool($exclusiveMinimum)) {
            if ($exclusiveMinimum && (is_int($minimum) || is_float($minimum)) && $value <= $minimum) {
                $errors[] = $this->error($pointer, $field, 'Value must be greater than ' . $minimum);
            }
        } elseif ((is_int($exclusiveMinimum) || is_float($exclusiveMinimum)) && $value <= $exclusiveMinimum) {
            $errors[] = $this->error($pointer, $field, 'Value must be greater than ' . $exclusiveMinimum);
        }

        $exclusiveMaximum = $schema['exclusiveMaximum'] ?? null;

        if (is_bool($exclusiveMaximum)) {
            if ($exclusiveMaximum && (is_int($maximum) || is_float($maximum)) && $value >= $maximum) {
                $errors[] = $this->error($pointer, $field, 'Value must be less than ' . $maximum);
            }
        } elseif ((is_int($exclusiveMaximum) || is_float($exclusiveMaximum)) && $value >= $exclusiveMaximum) {
            $errors[] = $this->error($pointer, $field, 'Value must be less than ' . $exclusiveMaximum);
        }

        $multipleOf = $schema['multipleOf'] ?? null;

        if ((is_int($multipleOf) || is_float($multipleOf)) && $multipleOf > 0) {
            $ratio = $value / $multipleOf;

            if (abs($ratio - round($ratio)) > 1e-9) {
                $errors[] = $this->error($pointer, $field, 'Value must be a multiple of ' . $multipleOf);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $value
     * @param array<string, mixed> $schema
     * @param array<string, true> $activeRefs
     * @param list<ValidationError> $errors
     */
    private function validateObject(
        array $value,
        array $schema,
        string $pointer,
        string $field,
        array $activeRefs,
        array &$errors,
    ): void {
        $required = $schema['required'] ?? null;

        if (is_array($required)) {
            foreach ($required as $requiredName) {
                if (!is_string($requiredName)) {
                    continue;
                }

                if (!array_key_exists($requiredName, $value)) {
                    $childPointer = self::childPointer($pointer, $requiredName);
                    $childField = self::childField($field, $requiredName);
                    $errors[] = $this->error(
                        $childPointer,
                        $childField,
                        'Required property "' . $requiredName . '" is missing',
                    );
                }
            }
        }

        $properties = $schema['properties'] ?? null;
        $propertySchemas = [];

        if (is_array($properties)) {
            foreach ($properties as $name => $propertySchema) {
                $propertyName = (string) $name;

                if (!is_array($propertySchema)) {
                    continue;
                }

                /** @var array<string, mixed> $propertySchema */
                $propertySchemas[$propertyName] = $propertySchema;

                if (!array_key_exists($propertyName, $value)) {
                    continue;
                }

                $this->validateNode(
                    $value[$propertyName],
                    $propertySchema,
                    self::childPointer($pointer, $propertyName),
                    self::childField($field, $propertyName),
                    $activeRefs,
                    $errors,
                );
            }
        }

        $additional = $schema['additionalProperties'] ?? true;

        foreach ($value as $key => $item) {
            $keyName = (string) $key;

            if (isset($propertySchemas[$keyName])) {
                continue;
            }

            if ($additional === false) {
                $errors[] = $this->error(
                    self::childPointer($pointer, $keyName),
                    self::childField($field, $keyName),
                    'Additional property "' . $keyName . '" is not allowed',
                );
                continue;
            }

            if (is_array($additional)) {
                /** @var array<string, mixed> $additional */
                $this->validateNode(
                    $item,
                    $additional,
                    self::childPointer($pointer, $keyName),
                    self::childField($field, $keyName),
                    $activeRefs,
                    $errors,
                );
            }
        }

        $count = count($value);

        if (isset($schema['minProperties']) && is_int($schema['minProperties']) && $count < $schema['minProperties']) {
            $errors[] = $this->error(
                $pointer,
                $field,
                'Object must contain at least ' . $schema['minProperties'] . ' properties',
            );
        }

        if (isset($schema['maxProperties']) && is_int($schema['maxProperties']) && $count > $schema['maxProperties']) {
            $errors[] = $this->error(
                $pointer,
                $field,
                'Object must contain at most ' . $schema['maxProperties'] . ' properties',
            );
        }
    }

    /**
     * @param list<mixed> $value
     * @param array<string, mixed> $schema
     * @param array<string, true> $activeRefs
     * @param list<ValidationError> $errors
     */
    private function validateArray(
        array $value,
        array $schema,
        string $pointer,
        string $field,
        array $activeRefs,
        array &$errors,
    ): void {
        $count = count($value);

        if (isset($schema['minItems']) && is_int($schema['minItems']) && $count < $schema['minItems']) {
            $errors[] = $this->error(
                $pointer,
                $field,
                'Array must contain at least ' . $schema['minItems'] . ' items',
            );
        }

        if (isset($schema['maxItems']) && is_int($schema['maxItems']) && $count > $schema['maxItems']) {
            $errors[] = $this->error(
                $pointer,
                $field,
                'Array must contain at most ' . $schema['maxItems'] . ' items',
            );
        }

        $items = $schema['items'] ?? null;

        if (is_array($items)) {
            foreach ($value as $index => $item) {
                $this->validateNode(
                    $item,
                    $items,
                    $pointer . '/' . $index,
                    $field === '' ? (string) $index : $field . '.' . $index,
                    $activeRefs,
                    $errors,
                );
            }
        }

        if (($schema['uniqueItems'] ?? false) === true) {
            $seen = [];

            foreach ($value as $item) {
                $key = serialize($item);

                if (isset($seen[$key])) {
                    $errors[] = $this->error($pointer, $field, 'Array items must be unique');
                    break;
                }

                $seen[$key] = true;
            }
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, true> $activeRefs
     * @param list<ValidationError> $errors
     */
    private function validateCombinators(
        mixed $value,
        array $schema,
        string $pointer,
        string $field,
        array $activeRefs,
        array &$errors,
    ): void {
        $allOf = $schema['allOf'] ?? null;

        if (is_array($allOf)) {
            foreach ($allOf as $member) {
                if (!is_array($member)) {
                    continue;
                }

                /** @var array<string, mixed> $member */
                $this->validateNode($value, $member, $pointer, $field, $activeRefs, $errors);
            }
        }

        $anyOf = $schema['anyOf'] ?? null;

        if (is_array($anyOf)) {
            $matched = false;

            foreach ($anyOf as $member) {
                if (!is_array($member)) {
                    continue;
                }

                /** @var array<string, mixed> $member */
                $memberErrors = [];
                $this->validateNode($value, $member, $pointer, $field, $activeRefs, $memberErrors);

                if ($memberErrors === []) {
                    $matched = true;
                    break;
                }
            }

            if (!$matched) {
                $errors[] = $this->error($pointer, $field, 'Value does not match any schema in anyOf');
            }
        }

        $oneOf = $schema['oneOf'] ?? null;

        if (is_array($oneOf)) {
            $matchedCount = 0;

            foreach ($oneOf as $member) {
                if (!is_array($member)) {
                    continue;
                }

                /** @var array<string, mixed> $member */
                $memberErrors = [];
                $this->validateNode($value, $member, $pointer, $field, $activeRefs, $memberErrors);

                if ($memberErrors === []) {
                    $matchedCount++;
                }
            }

            if ($matchedCount !== 1) {
                $errors[] = $this->error(
                    $pointer,
                    $field,
                    'Value must match exactly one schema in oneOf (matched ' . $matchedCount . ')',
                );
            }
        }

        $not = $schema['not'] ?? null;

        if (is_array($not)) {
            /** @var array<string, mixed> $not */
            $notErrors = [];
            $this->validateNode($value, $not, $pointer, $field, $activeRefs, $notErrors);

            if ($notErrors === []) {
                $errors[] = $this->error($pointer, $field, 'Value must not match schema in not');
            }
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    private static function extractTypes(array $schema): array
    {
        $type = $schema['type'] ?? null;

        if (is_string($type)) {
            return [$type];
        }

        if (is_array($type)) {
            $types = [];

            foreach ($type as $item) {
                if (is_string($item)) {
                    $types[] = $item;
                }
            }

            return $types;
        }

        return [];
    }

    /**
     * @param list<string> $types
     */
    private function matchesAnyType(mixed $value, array $types): bool
    {
        foreach ($types as $type) {
            if (self::matchesType($value, $type)) {
                return true;
            }
        }

        return false;
    }

    private static function matchesType(mixed $value, string $type): bool
    {
        return match ($type) {
            'null' => $value === null,
            'boolean' => is_bool($value),
            'integer' => is_int($value)
                || (is_float($value) && is_finite($value) && floor($value) === $value),
            'number' => is_int($value) || is_float($value),
            'string' => is_string($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value) && ($value === [] || !array_is_list($value)),
            default => true,
        };
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function hasObjectKeywords(array $schema): bool
    {
        foreach (['properties', 'required', 'additionalProperties', 'minProperties', 'maxProperties'] as $key) {
            if (array_key_exists($key, $schema)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function hasArrayKeywords(array $schema): bool
    {
        foreach (['items', 'minItems', 'maxItems', 'uniqueItems'] as $key) {
            if (array_key_exists($key, $schema)) {
                return true;
            }
        }

        return false;
    }

    private static function jsonEquals(mixed $left, mixed $right): bool
    {
        if ((is_int($left) || is_float($left)) && (is_int($right) || is_float($right))) {
            return (float) $left === (float) $right;
        }

        return $left === $right;
    }

    private static function stringLength(string $value): int
    {
        // Invalid caller-supplied pattern is expected; failure is reported via false.
        $count = @preg_match_all('/./us', $value);

        return is_int($count) ? $count : strlen($value);
    }

    private static function matchesFormat(string $format, string $value): ?bool
    {
        return match (strtolower($format)) {
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            'uuid' => preg_match(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD',
                $value,
            ) === 1,
            'date' => self::matchesDate($value),
            'date-time' => self::matchesDateTime($value),
            'uri', 'url' => filter_var($value, FILTER_VALIDATE_URL) !== false,
            'ipv4' => filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
            'ipv6' => filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false,
            'hostname' => filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false,
            default => null,
        };
    }

    private static function matchesDate(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $matches) !== 1) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }

    private static function matchesDateTime(string $value): bool
    {
        if (
            preg_match(
                '/^\d{4}-\d{2}-\d{2}[Tt ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:[Zz]|[+-]\d{2}:\d{2})$/D',
                $value,
            ) !== 1
        ) {
            return false;
        }

        try {
            new DateTimeImmutable($value);
        } catch (Exception) {
            return false;
        }

        return true;
    }

    private static function describeType(mixed $value): string
    {
        if (is_int($value)) {
            return 'integer';
        }

        if (is_float($value)) {
            return 'number';
        }

        if (is_bool($value)) {
            return 'boolean';
        }

        if (is_string($value)) {
            return 'string';
        }

        if ($value === null) {
            return 'null';
        }

        if (is_array($value)) {
            return array_is_list($value) ? 'array' : 'object';
        }

        return get_debug_type($value);
    }

    private static function normalize(mixed $value): mixed
    {
        if ($value instanceof JsonSerializable) {
            $value = $value->jsonSerialize();
        }

        if (is_object($value)) {
            $value = get_object_vars($value);
        }

        if (is_array($value)) {
            $normalized = [];

            foreach ($value as $key => $item) {
                $normalized[$key] = self::normalize($item);
            }

            return $normalized;
        }

        return $value;
    }

    private static function childPointer(string $pointer, string $key): string
    {
        return $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], $key);
    }

    private static function childField(string $field, string $key): string
    {
        return $field === '' ? $key : $field . '.' . $key;
    }

    private function error(string $pointer, string $field, string $message): ValidationError
    {
        return new ValidationError(
            self::locationFromPointer($pointer),
            $pointer,
            $field,
            $message,
        );
    }

    private static function locationFromPointer(string $pointer): string
    {
        if ($pointer === '' || $pointer[0] !== '/') {
            return ValidationError::LOCATION_BODY;
        }

        $segment = explode('/', substr($pointer, 1), 2)[0];
        $decoded = str_replace(['~1', '~0'], ['/', '~'], $segment);

        return match ($decoded) {
            ValidationError::LOCATION_PATH,
            ValidationError::LOCATION_QUERY,
            ValidationError::LOCATION_HEADER,
            ValidationError::LOCATION_COOKIE,
            ValidationError::LOCATION_BODY,
            ValidationError::LOCATION_RESPONSE => $decoded,
            default => ValidationError::LOCATION_BODY,
        };
    }
}
