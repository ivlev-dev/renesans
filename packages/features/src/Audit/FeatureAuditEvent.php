<?php

declare(strict_types=1);

namespace Renesans\Features\Audit;

use InvalidArgumentException;

final readonly class FeatureAuditEvent
{
    public const string ACTION_CREATED = 'feature.created';
    public const string ACTION_UPDATED = 'feature.updated';
    public const string ACTION_DELETED = 'feature.deleted';

    public string $actor;

    /**
     * @var array<string, bool|int|string|null>
     */
    public array $details;

    /**
     * @param array<array-key, mixed> $details
     */
    public function __construct(
        public int $timestamp,
        public string $action,
        public string $flag,
        string $actor = 'system',
        array $details = [],
    ) {
        if ($timestamp < 0) {
            throw new InvalidArgumentException('Feature audit timestamp must not be negative');
        }

        $normalizedAction = trim($action);
        if ($normalizedAction === '' || str_contains($normalizedAction, "\0")) {
            throw new InvalidArgumentException(
                'Feature audit action must be a non-empty string without null bytes',
            );
        }

        if (trim($flag) === '' || str_contains($flag, "\0")) {
            throw new InvalidArgumentException(
                'Feature audit flag name must be a non-empty string without null bytes',
            );
        }

        $normalizedActor = trim($actor);
        if (str_contains($normalizedActor, "\0")) {
            throw new InvalidArgumentException('Feature audit actor must not contain null bytes');
        }

        $this->actor = $normalizedActor === '' ? 'system' : $normalizedActor;
        $this->details = self::normalizeDetails($details);
    }

    /**
     * @return array{
     *     timestamp: int,
     *     action: string,
     *     flag: string,
     *     actor: string,
     *     details: array<string, bool|int|string|null>
     * }
     */
    public function toArray(): array
    {
        return [
            'timestamp' => $this->timestamp,
            'action' => $this->action,
            'flag' => $this->flag,
            'actor' => $this->actor,
            'details' => $this->details,
        ];
    }

    /**
     * @param array<array-key, mixed> $details
     * @return array<string, bool|int|string|null>
     */
    private static function normalizeDetails(array $details): array
    {
        $normalized = [];

        foreach ($details as $key => $value) {
            if (!is_string($key) || trim($key) === '' || str_contains($key, "\0")) {
                throw new InvalidArgumentException(
                    'Feature audit detail keys must be non-empty strings without null bytes',
                );
            }

            if ($value !== null && !is_bool($value) && !is_int($value) && !is_string($value)) {
                throw new InvalidArgumentException(
                    'Feature audit detail values must be scalar or null',
                );
            }

            if (is_string($value) && str_contains($value, "\0")) {
                throw new InvalidArgumentException(
                    'Feature audit detail strings must not contain null bytes',
                );
            }

            $normalized[$key] = $value;
        }

        return $normalized;
    }
}
