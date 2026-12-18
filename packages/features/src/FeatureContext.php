<?php

declare(strict_types=1);

namespace Renesans\Features;

use Stringable;

final readonly class FeatureContext
{
    private const BUCKET_KEYS = ['bucketKey', 'id', 'user_id', 'userId', 'email'];

    private const IDENTITY_KEYS = [
        'bucketKey',
        'id',
        'user_id',
        'userId',
        'email',
        'tenant',
        'tenant_id',
        'tenantId',
    ];

    /**
     * @param array<string, mixed> $context
     */
    public function __construct(private array $context = [])
    {
    }

    public function bucketKey(): ?string
    {
        $user = $this->userContext();

        foreach (self::BUCKET_KEYS as $key) {
            $value = self::scalarString($this->context[$key] ?? null);
            if ($value === null && $user !== null) {
                $value = self::scalarString($user[$key] ?? null);
            }
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function identities(): array
    {
        $identities = [];
        $seen = [];
        $user = $this->userContext();

        foreach (self::IDENTITY_KEYS as $key) {
            $value = self::scalarString($this->context[$key] ?? null);
            if ($value !== null && !isset($seen[$value])) {
                $seen[$value] = true;
                $identities[] = $value;
            }
            if ($user !== null) {
                $nested = self::scalarString($user[$key] ?? null);
                if ($nested !== null && !isset($seen[$nested])) {
                    $seen[$nested] = true;
                    $identities[] = $nested;
                }
            }
        }

        return $identities;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->context) ? $this->context[$key] : $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->context);
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->context;
    }

    /**
     * @return array<mixed, mixed>|null
     */
    private function userContext(): ?array
    {
        $user = $this->context['user'] ?? null;

        return is_array($user) ? $user : null;
    }

    private static function scalarString(mixed $value): ?string
    {
        if (is_string($value)) {
            $string = trim($value);

            return $string === '' ? null : $string;
        }

        if (is_int($value) || is_float($value) || $value instanceof Stringable) {
            $string = trim((string) $value);

            return $string === '' ? null : $string;
        }

        return null;
    }
}
