<?php

declare(strict_types=1);

namespace Renesans\Validation;

use Closure;
use Stringable;
use Renesans\Validation\Internal\MessageFormatter;
use Renesans\Validation\Internal\Path;

final class ValidationContext
{
    /** @var list<Violation> */
    private array $violations = [];

    private ?MessageTranslatorInterface $messageTranslator = null;

    private ?PresenceCheckerInterface $presenceChecker = null;

    /** @var (Closure(mixed, string): void)|null */
    private ?Closure $nestedValidator = null;

    /** @var (Closure(string): array{found: bool, value: mixed})|null */
    private ?Closure $pathResolver = null;

    /**
     * @param list<string>|null $groups
     */
    public function __construct(
        private readonly mixed $root,
        private readonly ?array $groups = null,
    ) {
    }

    public function addViolation(
        string $path,
        string $message,
        string $code,
        mixed $invalidValue = null,
        ?string $constraintClass = null,
    ): void {
        $this->violations[] = new Violation($path, $message, $code, $invalidValue, $constraintClass);
    }

    /**
     * Formats a violation message, using a custom message verbatim or consulting
     * the configured translator under the "validation.<key>" namespace.
     *
     * @param array<string, mixed> $params
     */
    public function message(
        string $key,
        ?string $custom,
        string $default,
        array $params,
        string $path,
    ): string {
        if (!array_key_exists('field', $params)) {
            $params['field'] = $path;
        }

        if ($custom !== null) {
            return MessageFormatter::format($custom, $params);
        }

        if ($this->messageTranslator !== null) {
            $fullKey = str_starts_with($key, 'validation.') ? $key : 'validation.' . $key;
            $replace = [];
            foreach ($params as $name => $value) {
                $replace[$name] = self::normalizeReplacement($value);
            }

            $translated = $this->messageTranslator->translate($fullKey, $replace);

            if ($translated !== null && $translated !== '' && $translated !== $fullKey) {
                return MessageFormatter::format($translated, $params);
            }
        }

        return MessageFormatter::format($default, $params);
    }

    public function setMessageTranslator(?MessageTranslatorInterface $translator): void
    {
        $this->messageTranslator = $translator;
    }

    public function getMessageTranslator(): ?MessageTranslatorInterface
    {
        return $this->messageTranslator;
    }

    public function setPresenceChecker(?PresenceCheckerInterface $checker): void
    {
        $this->presenceChecker = $checker;
    }

    public function getPresenceChecker(): ?PresenceCheckerInterface
    {
        return $this->presenceChecker;
    }

    /**
     * @param (Closure(mixed, string): void)|null $validator
     */
    public function setNestedValidator(?Closure $validator): void
    {
        $this->nestedValidator = $validator;
    }

    /**
     * Validates a nested DTO or iterable of DTOs using the validator that owns this context.
     */
    public function validateNested(mixed $value, string $path): void
    {
        if ($this->nestedValidator === null) {
            return;
        }

        ($this->nestedValidator)($value, $path);
    }

    /**
     * @param (Closure(string): array{found: bool, value: mixed})|null $resolver
     */
    public function setPathResolver(?Closure $resolver): void
    {
        $this->pathResolver = $resolver;
    }

    /**
     * Resolves a root-relative path (dot and bracket notation) to a value.
     *
     * @return array{found: bool, value: mixed}
     */
    public function resolvePath(string $path): array
    {
        if ($this->pathResolver !== null) {
            return ($this->pathResolver)($path);
        }

        $current = $this->root;

        foreach (Path::segments($path) as $segment) {
            if (is_array($current)) {
                $key = self::arrayKey($segment);
                if (!array_key_exists($key, $current)) {
                    return ['found' => false, 'value' => null];
                }
                $current = $current[$key];

                continue;
            }

            if (is_object($current)) {
                $properties = get_object_vars($current);
                if (!array_key_exists($segment, $properties)) {
                    return ['found' => false, 'value' => null];
                }
                $current = $properties[$segment];

                continue;
            }

            return ['found' => false, 'value' => null];
        }

        return ['found' => true, 'value' => $current];
    }

    /**
     * Resolves a sibling field relative to the parent path of the current property.
     *
     * @return array{found: bool, value: mixed}
     */
    public function resolveSiblingValue(string $currentPath, string $field): array
    {
        if (str_contains($field, '.') || str_contains($field, '[')) {
            return $this->resolvePath($field);
        }

        $parent = Path::parent($currentPath);
        if ($parent !== '') {
            $resolved = $this->resolvePath($parent . '.' . $field);
            if ($resolved['found']) {
                return $resolved;
            }
        }

        return $this->resolvePath($field);
    }

    /**
     * @return list<Violation>
     */
    public function getViolations(): array
    {
        return $this->violations;
    }

    public function getRoot(): mixed
    {
        return $this->root;
    }

    /**
     * @return list<string>|null
     */
    public function getGroups(): ?array
    {
        return $this->groups;
    }

    public function isGroupActive(string ...$groups): bool
    {
        if ($this->groups === null || $this->groups === []) {
            return true;
        }

        if ($groups === []) {
            return true;
        }

        return array_intersect($groups, $this->groups) !== [];
    }

    private static function normalizeReplacement(mixed $value): mixed
    {
        if (is_bool($value) || is_array($value) || (is_object($value) && !$value instanceof Stringable)) {
            return MessageFormatter::stringify($value);
        }

        if (is_resource($value)) {
            return MessageFormatter::stringify($value);
        }

        return $value;
    }

    private static function arrayKey(string $segment): string|int
    {
        if ($segment !== '' && ctype_digit($segment) && (string) (int) $segment === $segment) {
            return (int) $segment;
        }

        return $segment;
    }
}
