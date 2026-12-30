<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Internal;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use Renesans\MongoDb\Bson\ObjectId;
use Renesans\MongoDb\Odm\ClassMetadata;
use Renesans\MongoDb\Odm\Exception\OdmException;
use Renesans\MongoDb\Odm\MetadataFactory;

final class DocumentMapper
{
    private const LOGICAL_OPERATORS = ['$and', '$or', '$nor'];

    private const CONDITION_OPERATORS = [
        '$eq',
        '$ne',
        '$gt',
        '$gte',
        '$lt',
        '$lte',
        '$in',
        '$nin',
        '$exists',
        '$size',
        '$type',
        '$regex',
        '$options',
    ];

    private const SORT_META = ['textScore', 'indexKey'];

    private const SORT_DIRECTIONS = ['asc', 'desc', 'ascending', 'descending', 'hashed'];

    /** @var array<string, ReflectionProperty> */
    private array $reflections = [];

    /** @var array<string, ?string> */
    private array $typeNames = [];

    public function __construct(
        private readonly MetadataFactory $factory,
    ) {
    }

    /**
     * @return array{initialized: bool, value: mixed}
     */
    public function readProperty(object $document, ClassMetadata $metadata, string $property): array
    {
        $reflection = $this->propertyReflection($metadata, $property);

        if (!$reflection->isInitialized($document)) {
            return ['initialized' => false, 'value' => null];
        }

        return ['initialized' => true, 'value' => $reflection->getValue($document)];
    }

    public function setProperty(object $document, ClassMetadata $metadata, string $property, mixed $value): void
    {
        $reflection = $this->propertyReflection($metadata, $property);
        $this->assignProperty($document, $reflection, $metadata, $property, $value);
    }

    public function ensureId(object $document, ClassMetadata $metadata): mixed
    {
        $reflection = $this->propertyReflection($metadata, $metadata->idProperty);

        if ($reflection->isInitialized($document)) {
            $current = $reflection->getValue($document);

            if ($current !== null) {
                return $current;
            }
        }

        $idType = $metadata->getIdType();

        if ($idType === 'int') {
            throw new OdmException(
                'Cannot generate identifier for document "' . $metadata->entityClass
                . '": int identifier must be assigned before persist',
            );
        }

        $id = $idType === 'string' ? ObjectId::generate()->toHex() : ObjectId::generate();
        $this->assignProperty($document, $reflection, $metadata, $metadata->idProperty, $id);

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    public function extract(object $document, ClassMetadata $metadata, bool $generateId = false): array
    {
        $result = [];
        $idReflection = $this->propertyReflection($metadata, $metadata->idProperty);

        if ($idReflection->isInitialized($document)) {
            $idValue = $idReflection->getValue($document);
        } else {
            $idValue = null;
        }

        if ($idValue === null && $generateId) {
            $idValue = $this->ensureId($document, $metadata);
        }

        if ($idValue !== null) {
            $result['_id'] = $idValue;
        }

        foreach ($metadata->fieldMap as $property => $fieldName) {
            $reflection = $this->propertyReflection($metadata, $property);

            if (!$reflection->isInitialized($document)) {
                continue;
            }

            $result[$fieldName] = $reflection->getValue($document);
        }

        foreach ($metadata->referenceMap as $property => $reference) {
            $reflection = $this->propertyReflection($metadata, $property);

            if (!$reflection->isInitialized($document)) {
                continue;
            }

            $value = $reflection->getValue($document);

            if ($reference->many) {
                if ($value === null) {
                    $result[$reference->name] = [];
                    continue;
                }

                if ($value instanceof \Traversable) {
                    $value = iterator_to_array($value, false);
                }

                if (!is_array($value)) {
                    $value = [$value];
                }

                $ids = [];
                foreach ($value as $item) {
                    $referenceId = $this->extractReferenceId($item);
                    if ($referenceId !== null) {
                        $ids[] = $referenceId;
                    }
                }

                $result[$reference->name] = $ids;
                continue;
            }

            $result[$reference->name] = $value === null ? null : $this->extractReferenceId($value);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $raw
     */
    public function hydrateFields(object $document, ClassMetadata $metadata, array $raw): void
    {
        if (array_key_exists('_id', $raw)) {
            $id = $this->convertIdForProperty($metadata, $raw['_id']);
            $reflection = $this->propertyReflection($metadata, $metadata->idProperty);
            $this->assignProperty($document, $reflection, $metadata, $metadata->idProperty, $id);
        }

        foreach ($metadata->fieldMap as $property => $fieldName) {
            if (!array_key_exists($fieldName, $raw)) {
                continue;
            }

            $reflection = $this->propertyReflection($metadata, $property);
            $value = $this->convertFieldValue($raw[$fieldName], $metadata, $property);
            $this->assignProperty($document, $reflection, $metadata, $property, $value);
        }
    }

    public function convertIdForProperty(ClassMetadata $metadata, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        $idType = $metadata->getIdType();

        if ($idType === 'string') {
            if ($value instanceof ObjectId) {
                return $value->toHex();
            }

            return is_scalar($value) ? (string) $value : $value;
        }

        if ($idType === 'int') {
            if (is_int($value)) {
                return $value;
            }

            if (is_string($value) && preg_match('/^-?[0-9]+$/', $value) === 1) {
                return (int) $value;
            }

            return $value;
        }

        if ($value instanceof ObjectId) {
            return $value;
        }

        if (is_string($value) && preg_match('/^[0-9a-fA-F]{24}$/', $value) === 1) {
            try {
                return ObjectId::fromHex($value);
            } catch (\Throwable) {
                return $value;
            }
        }

        return $value;
    }

    public function convertLoadedValue(mixed $value, ?ReflectionType $type): mixed
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            $converted = [];
            foreach ($value as $key => $item) {
                $converted[$key] = $this->convertNestedValue($item);
            }

            return $converted;
        }

        return $this->convertSingleValueNamed($value, $this->targetTypeName($type));
    }

    public function extractReferenceId(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof ObjectId || is_string($value) || is_int($value)) {
            return $value;
        }

        if (is_object($value)) {
            $metadata = $this->factory->getMetadata($value::class);
            $id = $this->readProperty($value, $metadata, $metadata->idProperty);

            return $id['initialized'] ? $id['value'] : null;
        }

        throw new OdmException('Unsupported reference identifier value of type "' . get_debug_type($value) . '"');
    }

    public function normalizeIdForQuery(ClassMetadata $metadata, mixed $id): mixed
    {
        $idType = $metadata->getIdType();

        if ($id instanceof ObjectId) {
            return $idType === 'string' ? $id->toHex() : $id;
        }

        if (is_string($id)) {
            if ($idType === 'int' && preg_match('/^-?[0-9]+$/', $id) === 1) {
                return (int) $id;
            }

            if ($idType === 'object_id' && preg_match('/^[0-9a-fA-F]{24}$/', $id) === 1) {
                try {
                    return ObjectId::fromHex($id);
                } catch (\Throwable) {
                    return $id;
                }
            }

            return $id;
        }

        return $id;
    }

    public function canonicalId(mixed $id): ?string
    {
        if ($id === null) {
            return null;
        }

        if ($id instanceof ObjectId) {
            return $id->toHex();
        }

        if (is_scalar($id)) {
            return (string) $id;
        }

        throw new OdmException('Unsupported document identifier type "' . get_debug_type($id) . '"');
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public function snapshot(array $document): array
    {
        $snapshot = [];

        foreach ($document as $field => $value) {
            if ($field === '_id') {
                continue;
            }

            $snapshot[$field] = $this->canonicalize($value);
        }

        return $snapshot;
    }

    public function canonicalize(mixed $value): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if ($value instanceof ObjectId) {
            return ['__odm' => 'object_id', 'value' => $value->toHex()];
        }

        if ($value instanceof DateTimeInterface) {
            return ['__odm' => 'date', 'value' => $value->format('U.u')];
        }

        if (is_array($value)) {
            $items = [];
            foreach ($value as $key => $item) {
                $items[$key] = $this->canonicalize($item);
            }

            return ['__odm' => 'array', 'value' => $items];
        }

        if ($value instanceof \Traversable) {
            $items = [];
            foreach ($value as $key => $item) {
                $items[$key] = $this->canonicalize($item);
            }

            return ['__odm' => 'array', 'value' => $items];
        }

        if (is_object($value)) {
            if (method_exists($value, 'toDateTime')) {
                $date = $value->toDateTime();
                if ($date instanceof DateTimeInterface) {
                    return ['__odm' => 'date', 'value' => $date->format('U.u')];
                }
            }

            return ['__odm' => 'object', 'class' => $value::class, 'value' => serialize($value)];
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $criteria
     * @return array<string, mixed>
     */
    public function mapCriteria(ClassMetadata $metadata, array $criteria): array
    {
        return $this->mapCriteriaNode($metadata, $criteria);
    }

    /**
     * @param array<array-key, mixed> $criteria
     * @return array<string, mixed>
     */
    private function mapCriteriaNode(ClassMetadata $metadata, array $criteria): array
    {
        $result = [];

        foreach ($criteria as $key => $value) {
            if (!is_string($key) || $key === '') {
                throw new OdmException(
                    'Criteria field name must be a non-empty string in document "' . $metadata->entityClass . '"',
                );
            }

            if (str_contains($key, '$')) {
                if (in_array($key, self::LOGICAL_OPERATORS, true)) {
                    $result[$key] = $this->mapLogicalBranches($metadata, $value, $key);
                    continue;
                }

                if (str_starts_with($key, '$')) {
                    throw new OdmException(
                        'Criteria operator "' . $key . '" is not allowed in document "' . $metadata->entityClass
                        . '"; only "$and", "$or" and "$nor" are supported',
                    );
                }

                throw new OdmException(
                    'Criteria field "' . $key . '" must not contain "$" in document "' . $metadata->entityClass . '"',
                );
            }

            $field = $this->resolveCriteriaField($metadata, $key);

            if ($field === '_id') {
                $result['_id'] = $this->mapIdCriteriaValue($metadata, $this->mapCriteriaValue($key, $value));
                continue;
            }

            if (isset($metadata->referenceMap[$key])) {
                $targetMetadata = $this->factory->getMetadata($metadata->referenceMap[$key]->targetClass);
                $result[$field] = $this->mapReferenceCriteriaValue(
                    $this->mapCriteriaValue($key, $value),
                    $targetMetadata,
                );
                continue;
            }

            $result[$field] = $this->mapCriteriaValue($key, $value);
        }

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function mapLogicalBranches(ClassMetadata $metadata, mixed $branches, string $operator): array
    {
        if (!is_array($branches) || $branches === []) {
            throw new OdmException(
                'Criteria operator "' . $operator . '" requires a non-empty list of documents in document "'
                . $metadata->entityClass . '"',
            );
        }

        $result = [];

        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                throw new OdmException(
                    'Criteria operator "' . $operator . '" expects documents, got "' . get_debug_type($branch)
                    . '" in document "' . $metadata->entityClass . '"',
                );
            }

            $result[] = $this->mapCriteriaNode($metadata, $branch);
        }

        return $result;
    }

    private function resolveCriteriaField(ClassMetadata $metadata, string $key): string
    {
        $head = $key;
        $tail = '';

        if (str_contains($key, '.')) {
            $segments = explode('.', $key);

            foreach ($segments as $segment) {
                if ($segment === '') {
                    throw new OdmException(
                        'Criteria field "' . $key . '" contains an empty path segment in document "'
                        . $metadata->entityClass . '"',
                    );
                }
            }

            $head = $segments[0];
            $tail = substr($key, strlen($head));
        }

        if ($head === 'id' || $head === '_id' || $head === $metadata->idProperty) {
            return '_id' . $tail;
        }

        if (isset($metadata->fieldMap[$head])) {
            return $metadata->fieldMap[$head] . $tail;
        }

        if (isset($metadata->referenceMap[$head])) {
            return $metadata->referenceMap[$head]->name . $tail;
        }

        if ($this->isMappedFieldName($metadata, $head)) {
            return $key;
        }

        throw new OdmException(
            'Criteria field "' . $key . '" is not mapped in document "' . $metadata->entityClass . '"',
        );
    }

    private function isMappedFieldName(ClassMetadata $metadata, string $name): bool
    {
        if ($name === '_id' || in_array($name, $metadata->fieldMap, true)) {
            return true;
        }

        foreach ($metadata->referenceMap as $reference) {
            if ($reference->name === $name) {
                return true;
            }
        }

        return false;
    }

    private function mapCriteriaValue(string $field, mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $operators = [];

        foreach ($value as $key => $_) {
            if (is_string($key) && str_starts_with($key, '$')) {
                $operators[] = $key;
            }
        }

        if ($operators === []) {
            $this->assertNoOperatorKeys($field, $value);

            return $value;
        }

        if (count($operators) !== count($value)) {
            throw new OdmException(
                'Criteria value for field "' . $field . '" mixes operators with literal keys',
            );
        }

        foreach ($operators as $operator) {
            if (!in_array($operator, self::CONDITION_OPERATORS, true)) {
                throw new OdmException(
                    'Condition operator "' . $operator . '" for field "' . $field . '" is not allowed; supported: '
                    . implode(', ', self::CONDITION_OPERATORS),
                );
            }
        }

        foreach ($value as $operand) {
            if (is_array($operand)) {
                $this->assertNoOperatorKeys($field, $operand);
            }
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private function assertNoOperatorKeys(string $field, array $value): void
    {
        foreach ($value as $key => $item) {
            if (is_string($key) && str_starts_with($key, '$')) {
                throw new OdmException(
                    'Criteria operator "' . $key . '" is not allowed inside the value of field "' . $field . '"',
                );
            }

            if (is_array($item)) {
                $this->assertNoOperatorKeys($field, $item);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $sort
     * @return array<string, mixed>
     */
    public function mapSort(ClassMetadata $metadata, array $sort): array
    {
        $result = [];

        foreach ($sort as $key => $direction) {
            if (!is_string($key) || $key === '') {
                throw new OdmException(
                    'Sort field name must be a non-empty string in document "' . $metadata->entityClass . '"',
                );
            }

            if (str_contains($key, '$')) {
                throw new OdmException(
                    'Sort field "' . $key . '" must not contain "$" in document "' . $metadata->entityClass . '"',
                );
            }

            $result[$this->resolveCriteriaField($metadata, $key)] = $this->resolveSortDirection(
                $metadata,
                $key,
                $direction,
            );
        }

        return $result;
    }

    private function resolveSortDirection(ClassMetadata $metadata, string $field, mixed $direction): mixed
    {
        if ($direction === 1 || $direction === -1) {
            return $direction;
        }

        if (is_string($direction)) {
            $normalized = strtolower($direction);

            if (in_array($normalized, self::SORT_DIRECTIONS, true)) {
                return $normalized;
            }
        }

        if (is_array($direction)) {
            foreach (array_keys($direction) as $name) {
                if (is_string($name) && str_starts_with($name, '$') && $name !== '$meta') {
                    throw new OdmException(
                        'Sort operator "' . $name . '" for field "' . $field . '" in document "'
                        . $metadata->entityClass . '" is not allowed; only "$meta" is supported',
                    );
                }
            }

            if (
                count($direction) === 1
                && isset($direction['$meta'])
                && is_string($direction['$meta'])
                && in_array($direction['$meta'], self::SORT_META, true)
            ) {
                return ['$meta' => $direction['$meta']];
            }
        }

        throw new OdmException(
            'Sort direction for field "' . $field . '" in document "' . $metadata->entityClass
            . '" must be 1, -1, "asc", "desc" or {"$meta": "textScore"}',
        );
    }

    private function propertyReflection(ClassMetadata $metadata, string $property): ReflectionProperty
    {
        $key = $metadata->entityClass . "\0" . $property;

        return $this->reflections[$key] ??= new ReflectionProperty(
            $metadata->getPropertyDeclaringClass($property),
            $property,
        );
    }

    private function assignProperty(
        object $document,
        ReflectionProperty $reflection,
        ClassMetadata $metadata,
        string $property,
        mixed $value,
    ): void {
        if ($reflection->isReadOnly() && $reflection->isInitialized($document)) {
            $current = $reflection->getValue($document);
            if ($current === $value) {
                return;
            }

            throw new OdmException(
                'Cannot modify initialized readonly property "' . $metadata->entityClass . '::$' . $property . '"',
            );
        }

        try {
            $reflection->setValue($document, $value);
        } catch (\Throwable $exception) {
            throw new OdmException(
                'Failed to set property "' . $metadata->entityClass . '::$' . $property . '": '
                . $exception->getMessage(),
                0,
                $exception,
            );
        }
    }

    private function convertFieldValue(
        mixed $value,
        ClassMetadata $metadata,
        string $property,
    ): mixed {
        if ($value === null || is_int($value) || is_float($value) || is_bool($value)) {
            return $value;
        }

        if (is_array($value)) {
            $converted = [];
            foreach ($value as $key => $item) {
                $converted[$key] = $this->convertNestedValue($item);
            }

            return $converted;
        }

        $typeName = $this->propertyTargetTypeName($metadata, $property);

        if (is_string($value)) {
            if ($typeName !== ObjectId::class || preg_match('/^[0-9a-fA-F]{24}$/', $value) !== 1) {
                return $value;
            }

            try {
                return ObjectId::fromHex($value);
            } catch (\Throwable) {
                return $value;
            }
        }

        return $this->convertSingleValueNamed($value, $typeName);
    }

    private function propertyTargetTypeName(ClassMetadata $metadata, string $property): ?string
    {
        $key = $metadata->entityClass . "\0" . $property;

        if (array_key_exists($key, $this->typeNames)) {
            return $this->typeNames[$key];
        }

        $reflection = $this->propertyReflection($metadata, $property);

        return $this->typeNames[$key] = $this->targetTypeName($reflection->getType());
    }

    private function convertNestedValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $converted = [];
            foreach ($value as $key => $item) {
                $converted[$key] = $this->convertNestedValue($item);
            }

            return $converted;
        }

        if (is_object($value) && method_exists($value, 'toDateTime')) {
            $date = $value->toDateTime();
            if ($date instanceof DateTimeInterface) {
                return DateTimeImmutable::createFromInterface($date);
            }
        }

        return $value;
    }

    private function convertSingleValueNamed(mixed $value, ?string $typeName): mixed
    {
        if (is_object($value) && method_exists($value, 'toDateTime')) {
            $date = $value->toDateTime();
            if ($date instanceof DateTimeInterface) {
                $value = $date;
            }
        }

        if ($value instanceof DateTimeInterface) {
            if ($typeName === DateTimeImmutable::class) {
                return $value instanceof DateTimeImmutable
                    ? $value
                    : DateTimeImmutable::createFromInterface($value);
            }

            if ($typeName === DateTime::class) {
                return $value instanceof DateTime
                    ? $value
                    : DateTime::createFromInterface($value);
            }

            return $value;
        }

        if ($value instanceof ObjectId && $typeName === 'string') {
            return $value->toHex();
        }

        if (is_string($value) && $typeName === ObjectId::class && preg_match('/^[0-9a-fA-F]{24}$/', $value) === 1) {
            try {
                return ObjectId::fromHex($value);
            } catch (\Throwable) {
                return $value;
            }
        }

        return $value;
    }

    private function targetTypeName(?ReflectionType $type): ?string
    {
        if ($type instanceof ReflectionNamedType) {
            return $type->getName();
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if ($member instanceof ReflectionNamedType && $member->getName() !== 'null') {
                    return $member->getName();
                }
            }
        }

        return null;
    }

    private function mapIdCriteriaValue(ClassMetadata $metadata, mixed $value): mixed
    {
        if (is_array($value)) {
            if (!$this->isOperatorArray($value)) {
                return $value;
            }

            return $this->mapOperatorValues(
                $value,
                fn (mixed $item): mixed => $this->normalizeIdForQuery($metadata, $item),
            );
        }

        if (is_object($value) && !$value instanceof ObjectId) {
            $value = $this->extractReferenceId($value);
        }

        return $this->normalizeIdForQuery($metadata, $value);
    }

    private function mapReferenceCriteriaValue(mixed $value, ClassMetadata $targetMetadata): mixed
    {
        if (is_array($value)) {
            if ($this->isOperatorArray($value)) {
                return $this->mapOperatorValues(
                    $value,
                    fn (mixed $item): mixed => $this->mapReferenceCriteriaItem($item, $targetMetadata),
                );
            }

            $items = [];
            foreach ($value as $key => $item) {
                $items[$key] = $this->mapReferenceCriteriaItem($item, $targetMetadata);
            }

            return $items;
        }

        return $this->mapReferenceCriteriaItem($value, $targetMetadata);
    }

    private function mapReferenceCriteriaItem(mixed $item, ClassMetadata $targetMetadata): mixed
    {
        if (is_object($item) && !$item instanceof ObjectId) {
            $item = $this->extractReferenceId($item);
        }

        return $this->normalizeIdForQuery($targetMetadata, $item);
    }

    /**
     * @param array<string, mixed> $operators
     * @return array<string, mixed>
     */
    private function mapOperatorValues(array $operators, callable $mapper): array
    {
        $result = [];

        foreach ($operators as $operator => $operand) {
            if (in_array($operator, ['$in', '$nin', '$all'], true) && is_array($operand)) {
                $items = [];
                foreach ($operand as $key => $item) {
                    $items[$key] = $mapper($item);
                }

                $result[$operator] = $items;
                continue;
            }

            if (in_array($operator, ['$eq', '$ne'], true)) {
                $result[$operator] = $mapper($operand);
                continue;
            }

            $result[$operator] = $operand;
        }

        return $result;
    }

    /**
     * @param array<mixed> $value
     */
    private function isOperatorArray(array $value): bool
    {
        if ($value === []) {
            return false;
        }

        foreach ($value as $key => $_) {
            if (!is_string($key) || !str_starts_with($key, '$')) {
                return false;
            }
        }

        return true;
    }
}
