<?php

declare(strict_types=1);

namespace Renesans\Validation;

interface PresenceCheckerInterface
{
    /**
     * Check whether a record with the given column value exists in a resource.
     *
     * @param string $resource Resource name (for example a table or collection)
     * @param string $column Column or field name
     * @param mixed $value Value to look up
     * @param string|null $ignoreColumn Column to exclude from the lookup (for Unique updates)
     * @param mixed $ignoreValue Value identifying the current record
     */
    public function exists(
        string $resource,
        string $column,
        mixed $value,
        ?string $ignoreColumn = null,
        mixed $ignoreValue = null,
    ): bool;
}
