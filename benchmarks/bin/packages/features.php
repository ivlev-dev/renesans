<?php

declare(strict_types=1);

use Renesans\Features\ArrayFeatureStore;
use Renesans\Features\FeatureContext;
use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureManager;
use Renesans\Features\InMemoryFeatureStore;
use Renesans\Features\JsonFileFeatureStore;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$runBench = static function (string $name, string $notes, callable $operation) use ($budget, $warmup, $emit): void {
    try {
        for ($i = 0; $i < $warmup; $i++) {
            $operation();
        }

        $ops = 0;
        $elapsedNs = 0;
        $chunk = 32;

        while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $ops += $chunk;
            $chunk = min($chunk * 2, 8192);
        }

        $seconds = $elapsedNs / 1_000_000_000;
        $emit([
            'benchmark' => $name,
            'package' => 'features',
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
            'rtt_avg_ms' => null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ]);
    } catch (Throwable $error) {
        $emit([
            'benchmark' => $name,
            'package' => 'features',
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => $notes,
        ]);
    }
};

$flags = [
    'enabled' => new FeatureFlag('enabled', true, 'Always enabled', 100),
    'disabled' => new FeatureFlag('disabled', false, 'Disabled'),
    'zero' => new FeatureFlag('zero', true, 'Zero rollout', 0),
    'partial' => new FeatureFlag('partial', true, 'Half rollout', 50),
    'allow' => new FeatureFlag('allow', true, null, 0, [], ['alice@example.com'], ['bob@example.com']),
    'deny' => new FeatureFlag('deny', true, null, 100, [], [], ['tenant-1', 'bob@example.com']),
    'color' => new FeatureFlag('color', true, null, 100, ['red' => 20, 'green' => 30, 'blue' => 50]),
    'premium' => new FeatureFlag('premium', true, null, 0, ['a' => 50, 'b' => 50], ['tenant-1']),
];
$manager = FeatureManager::inMemory($flags);
$contexts = [];
for ($i = 0; $i < 512; $i++) {
    $contexts[] = ['id' => 'user-' . $i, 'email' => 'user' . $i . '@example.com', 'tenant' => 'tenant-' . ($i % 7)];
}
$contextIndex = 0;

$runBench('is_enabled_enabled', 'isEnabled on fully enabled flag with context', static function () use ($manager, $contexts, &$contextIndex): void {
    $context = $contexts[$contextIndex % 512];
    $contextIndex++;
    $manager->isEnabled('enabled', $context);
});

$runBench('is_enabled_disabled', 'isEnabled on disabled flag with context', static function () use ($manager, $contexts, &$contextIndex): void {
    $context = $contexts[$contextIndex % 512];
    $contextIndex++;
    $manager->isEnabled('disabled', $context);
});

$runBench('is_enabled_rollout_50', 'isEnabled rollout 50% with varied contexts', static function () use ($manager, $contexts, &$contextIndex): void {
    $context = $contexts[$contextIndex % 512];
    $contextIndex++;
    $manager->isEnabled('partial', $context);
});

$runBench('is_enabled_allow_deny', 'isEnabled allowList match and denyList check', static function () use ($manager): void {
    $manager->isEnabled('allow', ['email' => 'alice@example.com']);
    $manager->isEnabled('deny', ['tenant' => 'tenant-1']);
});

$runBench('variant_weighted', 'variant weighted choice with varied contexts', static function () use ($manager, $contexts, &$contextIndex): void {
    $context = $contexts[$contextIndex % 512];
    $contextIndex++;
    $manager->variant('color', $context);
});

$runBench('variant_allow_single', 'variant with allowList and two weighted variants', static function () use ($manager): void {
    $manager->variant('premium', ['tenant' => 'tenant-1']);
});

$runBench('feature_flag_from_array_to_array', 'FeatureFlag::fromArray + toArray full configuration', static function (): void {
    $flag = FeatureFlag::fromArray([
        'name' => 'checkout',
        'enabled' => true,
        'description' => 'Checkout redesign',
        'rolloutPercentage' => 25,
        'variants' => ['a' => 30, 'b' => 70],
        'allowList' => ['alice'],
        'denyList' => ['bob'],
    ]);
    $flag->toArray();
});

$context = new FeatureContext([
    'id' => 'u1',
    'email' => 'u@example.com',
    'tenant' => 't1',
    'user' => ['id' => 'nested', 'email' => 'nested@example.com'],
]);

$runBench('feature_context_bucket_key', 'FeatureContext::bucketKey with nested context', static function () use ($context): void {
    $context->bucketKey();
});

$runBench('feature_context_identities', 'FeatureContext::identities extraction and deduplication', static function () use ($context): void {
    $context->identities();
});

$arrayStore = new ArrayFeatureStore([
    'enabled' => true,
    'rollout' => 50,
    'config' => [
        'description' => 'Configured',
        'rolloutPercentage' => 25,
        'variants' => ['a' => 100],
        'allowList' => ['alice'],
        'denyList' => ['bob'],
    ],
]);

$runBench('array_store_get', 'ArrayFeatureStore::get hydrated flag', static function () use ($arrayStore): void {
    $arrayStore->get('config');
});

$inMemory = new InMemoryFeatureStore($flags);

$runBench('in_memory_store_get', 'InMemoryFeatureStore::get flag', static function () use ($inMemory): void {
    $inMemory->get('partial');
});

$jsonDir = sys_get_temp_dir() . '/renesans-bench-features-' . bin2hex(random_bytes(6));
if (!is_dir($jsonDir)) {
    mkdir($jsonDir, 0777, true);
}
$jsonPath = $jsonDir . '/flags.json';
$store = new JsonFileFeatureStore($jsonPath);
$store->set(new FeatureFlag('alpha', true, 'Alpha', 50, ['a' => 50, 'b' => 50], ['alice'], ['bob']));
$store->set(new FeatureFlag('beta', false, 'Beta'));
$store->all();
register_shutdown_function(static function () use ($jsonDir, $jsonPath): void {
    @unlink($jsonPath);
    @unlink($jsonPath . '.lock');
    foreach (glob($jsonDir . '/.features-*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($jsonDir);
});

$runBench('json_file_store_get_loaded', 'JsonFileFeatureStore::get after initial load', static function () use ($store): void {
    $store->get('alpha');
});

$defineCounter = 0;

$runBench('json_file_store_define', 'JsonFileFeatureStore::set lock + read + write flag', static function () use ($store, &$defineCounter): void {
    $defineCounter++;
    $store->set(new FeatureFlag('dynamic-' . ($defineCounter % 10), true, null, 25));
});
