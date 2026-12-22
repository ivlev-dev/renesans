<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Internal;

use Renesans\Validation\Attribute\Boolean;
use Renesans\Validation\Attribute\Choice;
use Renesans\Validation\Attribute\Count;
use Renesans\Validation\Attribute\DateTime as DateTimeConstraint;
use Renesans\Validation\Attribute\Each;
use Renesans\Validation\Attribute\Email;
use Renesans\Validation\Attribute\Integer;
use Renesans\Validation\Attribute\Length;
use Renesans\Validation\Attribute\NotBlank;
use Renesans\Validation\Attribute\Numeric;
use Renesans\Validation\Attribute\Positive;
use Renesans\Validation\Attribute\Range;
use Renesans\Validation\Attribute\Regex;
use Renesans\Validation\Attribute\Required;
use Renesans\Validation\Attribute\Url;
use Renesans\Validation\Attribute\Uuid;
use Renesans\Validation\Attribute\Valid;
use Renesans\Validation\ConstraintInterface;

/**
 * Applies validation constraints, date formats and nullability to schemas.
 *
 * @internal
 */
final class SchemaConstraintsApplier
{
    /**
     * @param array<string, mixed> $schema
     * @param list<ConstraintInterface> $constraints
     * @return array<string, mixed>
     */
    public function apply(array $schema, array $constraints): array
    {
        foreach ($constraints as $constraint) {
            if ($constraint instanceof Required || $constraint instanceof Valid) {
                continue;
            }

            if ($constraint instanceof NotBlank) {
                $current = isset($schema['minLength']) && is_int($schema['minLength']) ? $schema['minLength'] : 0;

                if ($current < 1) {
                    $schema['minLength'] = 1;
                }

                continue;
            }

            if ($constraint instanceof Length) {
                if ($constraint->min !== null) {
                    $schema['minLength'] = $constraint->min;
                }

                if ($constraint->max !== null) {
                    $schema['maxLength'] = $constraint->max;
                }

                continue;
            }

            if ($constraint instanceof Range) {
                if ($constraint->min !== null) {
                    $schema['minimum'] = $constraint->min;
                }

                if ($constraint->max !== null) {
                    $schema['maximum'] = $constraint->max;
                }

                continue;
            }

            if ($constraint instanceof Email) {
                $schema['format'] = 'email';

                if (!isset($schema['type']) && !isset($schema['$ref'])) {
                    $schema['type'] = 'string';
                }

                continue;
            }

            if ($constraint instanceof Url) {
                $schema['format'] = 'uri';

                if (!isset($schema['type']) && !isset($schema['$ref'])) {
                    $schema['type'] = 'string';
                }

                continue;
            }

            if ($constraint instanceof Regex) {
                $schema['pattern'] = $this->normalizePattern($constraint->pattern);

                if (!isset($schema['type']) && !isset($schema['$ref'])) {
                    $schema['type'] = 'string';
                }

                continue;
            }

            if ($constraint instanceof Choice) {
                $schema['enum'] = array_values($constraint->choices);

                continue;
            }

            if ($constraint instanceof Integer) {
                $schema['type'] = 'integer';

                continue;
            }

            if ($constraint instanceof Numeric) {
                $schema['type'] = 'number';

                continue;
            }

            if ($constraint instanceof Positive) {
                if ($constraint->allowZero) {
                    $schema['minimum'] = 0;
                } else {
                    $schema['exclusiveMinimum'] = 0;
                }

                continue;
            }

            if ($constraint instanceof Boolean) {
                $schema['type'] = 'boolean';

                continue;
            }

            if ($constraint instanceof DateTimeConstraint) {
                $schema['type'] = 'string';
                $schema['format'] = 'date-time';

                continue;
            }

            if ($constraint instanceof Uuid) {
                if (!isset($schema['type']) && !isset($schema['$ref'])) {
                    $schema['type'] = 'string';
                }

                $schema['format'] = 'uuid';

                continue;
            }

            if ($constraint instanceof Count) {
                if (!isset($schema['type']) && !isset($schema['$ref'])) {
                    $schema['type'] = 'array';
                }

                if ($constraint->min > 0) {
                    $schema['minItems'] = $constraint->min;
                }

                if ($constraint->max !== null) {
                    $schema['maxItems'] = $constraint->max;
                }

                continue;
            }

            if ($constraint instanceof Each) {
                if (!isset($schema['type']) && !isset($schema['$ref'])) {
                    $schema['type'] = 'array';
                }

                $items = $schema['items'] ?? [];

                if (!is_array($items)) {
                    $items = [];
                }

                /** @var array<string, mixed> $items */
                $nested = [];

                foreach ($constraint->constraints as $itemConstraint) {
                    if ($itemConstraint instanceof ConstraintInterface) {
                        $nested[] = $itemConstraint;
                    }
                }

                $schema['items'] = $this->apply($items, $nested);
            }
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function applyDateTimeFormat(array $schema, string $format): array
    {
        if (($schema['format'] ?? null) !== 'date-time') {
            return $schema;
        }

        $mapped = match ($format) {
            'Y-m-d' => 'date',
            'H:i:s' => 'time',
            default => null,
        };

        if ($mapped !== null) {
            $schema['format'] = $mapped;
        } else {
            $schema['x-php-format'] = $format;
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function applyNullable(array $schema): array
    {
        if (($schema['type'] ?? null) === 'null') {
            return $schema;
        }

        if ($schema === []) {
            return ['nullable' => true];
        }

        $schema['nullable'] = true;

        return $schema;
    }

    private function normalizePattern(string $pattern): string
    {
        if ($pattern === '') {
            return $pattern;
        }

        $delimiter = $pattern[0];

        if (ctype_alnum($delimiter) || $delimiter === '\\' || $delimiter === ' ') {
            return $pattern;
        }

        $length = strlen($pattern);

        for ($index = $length - 1; $index > 0; $index--) {
            if ($pattern[$index] !== $delimiter) {
                continue;
            }

            $backslashes = 0;

            for ($cursor = $index - 1; $cursor >= 0 && $pattern[$cursor] === '\\'; $cursor--) {
                $backslashes++;
            }

            if ($backslashes % 2 === 1) {
                continue;
            }

            $flags = substr($pattern, $index + 1);

            if ($flags !== '' && preg_match('/^[imsuxADSUXJ]+$/', $flags) !== 1) {
                continue;
            }

            return substr($pattern, 1, $index - 1);
        }

        return $pattern;
    }
}
