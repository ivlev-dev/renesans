<?php

declare(strict_types=1);

use Renesans\Http\Message\Response;
use Renesans\Webhooks\InMemoryWebhookDeliveryStore;
use Renesans\Webhooks\InMemoryWebhookStore;
use Renesans\Webhooks\JsonFileWebhookDeliveryStore;
use Renesans\Webhooks\JsonFileWebhookReplayStore;
use Renesans\Webhooks\SafeWebhookHttpClientInterface;
use Renesans\Webhooks\SafeWebhookUrlPolicy;
use Renesans\Webhooks\WebhookDeliveryRecord;
use Renesans\Webhooks\WebhookDispatcher;
use Renesans\Webhooks\WebhookEndpoint;
use Renesans\Webhooks\WebhookSecret;
use Renesans\Webhooks\WebhookSigner;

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

$runBench = static function (string $name, string $notes, callable $operation) use ($budget, $warmup, $emit, $quick): void {
    try {
        $emit([
            'benchmark' => $name,
            'package' => 'webhooks',
            'notes' => $notes,
        ] + \Renesans\Benchmarks\BenchmarkRunner::measure($operation, [
            'mode' => $quick ? 'quick' : 'full',
            'budget' => $budget,
            'warmup' => $warmup,
        ]));
    } catch (Throwable $error) {
        $emit([
            'benchmark' => $name,
            'package' => 'webhooks',
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => $notes,
        ]);
    }
};

$signer = new WebhookSigner();
$secret = new WebhookSecret(str_repeat('s', 32));
$body = '{"id":"wh-bench","event":"user.created","created_at":1700000000,"data":{"id":1}}';
$signature = $signer->sign($secret, 'wh-bench', $body, 1700000000);

$runBench('webhooks_sign_verify', 'WebhookSigner sign/verify HMAC-SHA256', static function () use ($signer, $secret, $body, $signature): void {
    $signer->verify($secret, 'wh-bench', $body, '1700000000', $signature, 1700000000);
});

$runBench('webhooks_sign', 'WebhookSigner sign payload', static function () use ($signer, $secret, $body): void {
    $signer->sign($secret, 'wh-bench', $body, 1700000000);
});

$store = new InMemoryWebhookStore();
$store->save(new WebhookEndpoint(
    id: 'ep-1',
    url: 'https://hooks.example.com/ep-1',
    secret: $secret,
    events: ['user.created'],
));
$client = new class () implements SafeWebhookHttpClientInterface {
    public function sendRequest(Psr\Http\Message\RequestInterface $request): Psr\Http\Message\ResponseInterface
    {
        return new Response(200, [], 'ok');
    }
};
$deliveries = new InMemoryWebhookDeliveryStore();
$dispatcher = new WebhookDispatcher(
    $store,
    $deliveries,
    $client,
    urlPolicy: new SafeWebhookUrlPolicy(allowPrivate: true, resolveDns: false),
    clock: static fn (): int => 1700000000,
);

$runBench('webhooks_dispatch_success', 'WebhookDispatcher dispatch to one endpoint (in-memory stores, fake safe client)', static function () use ($dispatcher): void {
    $dispatcher->dispatch('user.created', ['id' => 1]);
});

$directory = sys_get_temp_dir() . '/renesans-bench-webhooks-' . bin2hex(random_bytes(4));
$path = $directory . '/deliveries.json';
$jsonStore = new JsonFileWebhookDeliveryStore($path);

for ($i = 0; $i < 50; $i++) {
    $jsonStore->save(new WebhookDeliveryRecord(
        deliveryId: 'del-' . $i,
        webhookId: 'wh-' . $i,
        endpointId: 'ep-1',
        event: 'user.created',
        payload: $body,
        attempts: 1,
        maxAttempts: 3,
        nextAttemptAt: 1700000000,
        lastStatusCode: 500,
        lastError: 'HTTP 500',
        terminal: false,
        createdAt: 1700000000,
        updatedAt: 1700000000,
    ));
}

$runBench('webhooks_json_delivery_find', 'JsonFileWebhookDeliveryStore find via journal state cache (50 records)', static function () use ($jsonStore): void {
    $jsonStore->find('del-25');
});

$runBench('webhooks_json_delivery_save', 'JsonFileWebhookDeliveryStore append-only save of one record (50 live records, periodic compaction)', static function () use ($jsonStore, $body): void {
    $jsonStore->save(new WebhookDeliveryRecord(
        deliveryId: 'del-25',
        webhookId: 'wh-25',
        endpointId: 'ep-1',
        event: 'user.created',
        payload: $body,
        attempts: 1,
        maxAttempts: 3,
        nextAttemptAt: 1700000000,
        lastStatusCode: 500,
        lastError: 'HTTP 500',
        terminal: false,
        createdAt: 1700000000,
        updatedAt: 1700000000,
    ));
});

$replayStore = new JsonFileWebhookReplayStore($directory . '/replay.json');
$replayCounter = 0;
$runBench('webhooks_json_replay_remember', 'JsonFileWebhookReplayStore append remember with journal (new ids, periodic compaction)', static function () use ($replayStore, &$replayCounter): void {
    $replayStore->remember('evt-' . (++$replayCounter), 1700000000, 300);
});

if (is_dir($directory)) {
    foreach (glob($directory . '/*') ?: [] as $file) {
        @unlink($file);
    }

    @rmdir($directory);
}
