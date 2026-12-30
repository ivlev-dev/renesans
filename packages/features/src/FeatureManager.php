<?php

declare(strict_types=1);

namespace Renesans\Features;

use Closure;
use Renesans\Features\Audit\CallableFeatureAuditLog;
use Renesans\Features\Audit\FeatureAuditEvent;
use Renesans\Features\Audit\FeatureAuditLogInterface;
use Stringable;

final class FeatureManager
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
     * @var array<string, array{flag: FeatureFlag, allow: array<string, true>, deny: array<string, true>, variants: list<array{0: string, 1: int}>}>
     */
    private array $flagCache = [];

    /**
     * @var array<string, array{flag: FeatureFlag|null, fetchedAt: float}>
     */
    private array $storeCache = [];

    private const int STORE_CACHE_MAX_ENTRIES = 512;

    private readonly ?FeatureAuditLogInterface $audit;

    /**
     * @var Closure(): int
     */
    private readonly Closure $clock;

    private readonly float $storeCacheTtlSeconds;

    public function __construct(
        private readonly FeatureStoreInterface $store,
        private readonly bool $defaultEnabled = false,
        FeatureAuditLogInterface|callable|null $audit = null,
        ?Closure $clock = null,
        ?float $storeCacheTtlSeconds = 1.0,
    ) {
        if ($audit === null) {
            $this->audit = null;
        } elseif ($audit instanceof FeatureAuditLogInterface) {
            $this->audit = $audit;
        } else {
            $this->audit = new CallableFeatureAuditLog($audit);
        }

        $this->clock = $clock ?? static fn (): int => time();
        $ttl = $storeCacheTtlSeconds ?? 0.0;

        if (!is_finite($ttl) || $ttl < 0.0) {
            throw new \InvalidArgumentException('Feature manager store cache TTL must be a finite non-negative number');
        }

        $this->storeCacheTtlSeconds = $ttl;
    }

    /**
     * @param array<string, FeatureFlag> $flags
     */
    public static function inMemory(
        array $flags = [],
        bool $defaultEnabled = false,
        FeatureAuditLogInterface|callable|null $audit = null,
        ?Closure $clock = null,
    ): self {
        return new self(new InMemoryFeatureStore($flags), $defaultEnabled, $audit, $clock);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function isEnabled(string $name, array $context = []): bool
    {
        $flag = $this->flag($name);
        if ($flag === null) {
            return $this->defaultEnabled;
        }

        return $this->passes($flag, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function variant(string $name, array $context = [], string $default = 'default'): string
    {
        $flag = $this->flag($name);
        if ($flag === null) {
            return $default;
        }

        if (!$this->passes($flag, $context) || $flag->variants === []) {
            return $default;
        }

        $bucketKey = self::extractBucketKey($context);
        if ($bucketKey === null) {
            if (count($flag->variants) === 1) {
                return (string) array_key_first($flag->variants);
            }

            return $default;
        }

        $bucket = self::bucket($flag->name . ':variant:' . $bucketKey);

        foreach ($this->flagCache($flag)['variants'] as [$variant, $cumulative]) {
            if ($bucket < $cumulative) {
                return $variant;
            }
        }

        return $default;
    }

    public function define(FeatureFlag $flag, ?string $actor = null): void
    {
        $existed = $this->store->get($flag->name) !== null;
        $this->store->set($flag);
        $this->storeCache[$flag->name] = ['flag' => $flag, 'fetchedAt' => microtime(true)];
        $this->recordAudit(
            $existed ? FeatureAuditEvent::ACTION_UPDATED : FeatureAuditEvent::ACTION_CREATED,
            $flag,
            $actor,
        );
    }

    public function set(FeatureFlag $flag, ?string $actor = null): void
    {
        $this->define($flag, $actor);
    }

    public function get(string $name): ?FeatureFlag
    {
        return $this->flag($name);
    }

    public function has(string $name): bool
    {
        return $this->flag($name) !== null;
    }

    public function forget(string $name, ?string $actor = null): void
    {
        $existing = $this->store->get($name);
        $this->store->delete($name);
        $this->storeCache[$name] = ['flag' => null, 'fetchedAt' => microtime(true)];

        if ($existing !== null) {
            $this->recordAudit(FeatureAuditEvent::ACTION_DELETED, $existing, $actor);
        }
    }

    public function clearCache(): void
    {
        $this->storeCache = [];
        $this->flagCache = [];
    }

    /**
     * @return array<string, FeatureFlag>
     */
    public function all(): array
    {
        return $this->store->all();
    }

    /**
     * @return array<string, FeatureFlag>
     */
    public function active(): array
    {
        return array_filter(
            $this->store->all(),
            static fn (FeatureFlag $flag): bool => $flag->enabled,
        );
    }

    public function store(): FeatureStoreInterface
    {
        return $this->store;
    }

    private function flag(string $name): ?FeatureFlag
    {
        if ($this->storeCacheTtlSeconds > 0.0) {
            $cached = $this->storeCache[$name] ?? null;

            if ($cached !== null && microtime(true) - $cached['fetchedAt'] < $this->storeCacheTtlSeconds) {
                return $cached['flag'];
            }
        }

        $flag = $this->store->get($name);

        if ($this->storeCacheTtlSeconds > 0.0) {
            if (count($this->storeCache) >= self::STORE_CACHE_MAX_ENTRIES) {
                $this->storeCache = [];
            }

            $this->storeCache[$name] = ['flag' => $flag, 'fetchedAt' => microtime(true)];
        }

        return $flag;
    }

    private function recordAudit(string $action, FeatureFlag $flag, ?string $actor): void
    {
        if ($this->audit === null) {
            return;
        }

        $normalizedActor = $actor === null ? 'system' : trim($actor);

        $this->audit->record(new FeatureAuditEvent(
            timestamp: ($this->clock)(),
            action: $action,
            flag: $flag->name,
            actor: $normalizedActor === '' ? 'system' : $normalizedActor,
            details: [
                'enabled' => $flag->enabled,
                'rolloutPercentage' => $flag->rolloutPercentage,
                'variants' => count($flag->variants),
                'allowList' => count($flag->allowList),
                'denyList' => count($flag->denyList),
            ],
        ));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function passes(FeatureFlag $flag, array $context): bool
    {
        if (!$flag->enabled) {
            return false;
        }

        $hasDeny = $flag->denyList !== [];
        $hasAllow = $flag->allowList !== [];

        if ($hasDeny || $hasAllow) {
            $cache = $this->flagCache($flag);
            $deny = $cache['deny'];
            $allow = $cache['allow'];
            $user = $context['user'] ?? null;
            $user = is_array($user) ? $user : null;
            $allowMatched = false;

            foreach (self::IDENTITY_KEYS as $key) {
                $value = self::scalarString($context[$key] ?? null);

                if ($value !== null) {
                    if ($hasDeny && isset($deny[$value])) {
                        return false;
                    }
                    if ($hasAllow && !$allowMatched && isset($allow[$value])) {
                        $allowMatched = true;
                    }
                }

                if ($user !== null) {
                    $nested = self::scalarString($user[$key] ?? null);

                    if ($nested !== null) {
                        if ($hasDeny && isset($deny[$nested])) {
                            return false;
                        }
                        if ($hasAllow && !$allowMatched && isset($allow[$nested])) {
                            $allowMatched = true;
                        }
                    }
                }
            }

            if ($allowMatched) {
                return true;
            }
        }

        if ($flag->rolloutPercentage <= 0) {
            return false;
        }
        if ($flag->rolloutPercentage >= 100) {
            return true;
        }

        $bucketKey = self::extractBucketKey($context);
        if ($bucketKey === null) {
            return false;
        }

        return self::bucket($flag->name . ':' . $bucketKey) < $flag->rolloutPercentage;
    }

    /**
     * @return array{flag: FeatureFlag, allow: array<string, true>, deny: array<string, true>, variants: list<array{0: string, 1: int}>}
     */
    private function flagCache(FeatureFlag $flag): array
    {
        $cached = $this->flagCache[$flag->name] ?? null;
        if ($cached !== null && $cached['flag'] === $flag) {
            return $cached;
        }

        $allow = [];
        foreach ($flag->allowList as $item) {
            $allow[$item] = true;
        }

        $deny = [];
        foreach ($flag->denyList as $item) {
            $deny[$item] = true;
        }

        $variants = [];
        $cumulative = 0;
        foreach ($flag->variants as $variant => $weight) {
            $cumulative += $weight;
            $variants[] = [$variant, $cumulative];
        }

        $cached = [
            'flag' => $flag,
            'allow' => $allow,
            'deny' => $deny,
            'variants' => $variants,
        ];
        $this->flagCache[$flag->name] = $cached;

        return $cached;
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function extractBucketKey(array $context): ?string
    {
        $user = $context['user'] ?? null;
        $user = is_array($user) ? $user : null;

        foreach (self::BUCKET_KEYS as $key) {
            $value = self::scalarString($context[$key] ?? null);
            if ($value === null && $user !== null) {
                $value = self::scalarString($user[$key] ?? null);
            }
            if ($value !== null) {
                return $value;
            }
        }

        return null;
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

    private static function bucket(string $value): int
    {
        return crc32($value) % 100;
    }
}
