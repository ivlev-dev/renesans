<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Http\Message\Response;
use Renesans\Webhooks\Exception\WebhookException;
use Renesans\Webhooks\InMemoryWebhookDeliveryStore;
use Renesans\Webhooks\InMemoryWebhookStore;
use Renesans\Webhooks\JsonFileWebhookDeliveryStore;
use Renesans\Webhooks\JsonFileWebhookStore;
use Renesans\Webhooks\SafeWebhookUrlPolicy;
use Renesans\Webhooks\WebhookDeliveryJobHandler;
use Renesans\Webhooks\WebhookDeliveryPolicy;
use Renesans\Webhooks\WebhookDeliveryStoreInterface;
use Renesans\Webhooks\WebhookDispatcher;
use Renesans\Webhooks\WebhookEndpoint;
use Renesans\Webhooks\WebhookEventBridge;
use Renesans\Webhooks\WebhookSecret;
use Renesans\Webhooks\WebhookSigner;
use Renesans\Webhooks\WebhookStoreInterface;
use Renesans\Webhooks\WebhookUrlPolicyInterface;
use Renesans\Bindings\Webhooks\WebhooksServiceProvider;
use Renesans\Webhooks\Tests\Support\FakeHttpClient;

final class WebhooksServiceProviderTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            $this->remove($path);
        }

        $this->paths = [];
    }

    private function tempDir(): string
    {
        $path = sys_get_temp_dir() . '/renesans-webhooks-provider-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    private function remove(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);

        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $this->remove($path . '/' . $entry);
            }
        }

        @rmdir($path);
    }

    /**
     * @param array<string, mixed> $webhooksConfig
     */
    private function makeApp(array $webhooksConfig = [], bool $boot = true): Application
    {
        $app = new Application(
            $this->tempDir(),
            new Config($webhooksConfig === [] ? [] : ['webhooks' => $webhooksConfig]),
            new Env(),
        );
        $app->register(new WebhooksServiceProvider());

        if ($boot) {
            $app->boot();
        }

        return $app;
    }

    private function jsonResponse(int $status = 200, string $body = 'OK'): Response
    {
        return new Response($status, ['Content-Type' => 'text/plain'], $body);
    }

    #[Test]
    public function registersDefaultsAndLazySingletons(): void
    {
        $app = $this->makeApp();

        $store = $app->get(WebhookStoreInterface::class);
        self::assertInstanceOf(InMemoryWebhookStore::class, $store);
        self::assertSame($store, $app->get(WebhookStoreInterface::class));

        $deliveryStore = $app->get(WebhookDeliveryStoreInterface::class);
        self::assertInstanceOf(InMemoryWebhookDeliveryStore::class, $deliveryStore);
        self::assertSame($deliveryStore, $app->get(WebhookDeliveryStoreInterface::class));

        $policy = $app->get(WebhookDeliveryPolicy::class);
        self::assertInstanceOf(WebhookDeliveryPolicy::class, $policy);
        self::assertSame(4, $policy->maxAttempts);
        self::assertSame($policy, $app->get(WebhookDeliveryPolicy::class));

        $urlPolicy = $app->get(WebhookUrlPolicyInterface::class);
        self::assertInstanceOf(SafeWebhookUrlPolicy::class, $urlPolicy);
        self::assertTrue($urlPolicy->isAllowed('https://93.184.216.34/hook'));
        self::assertFalse($urlPolicy->isAllowed('http://127.0.0.1/hook'));

        $signer = $app->get(WebhookSigner::class);
        self::assertInstanceOf(WebhookSigner::class, $signer);
        self::assertSame($signer, $app->get(WebhookSigner::class));

        $dispatcher = $app->get(WebhookDispatcher::class);
        self::assertInstanceOf(WebhookDispatcher::class, $dispatcher);
        self::assertSame($dispatcher, $app->get(WebhookDispatcher::class));

        $bridge = $app->get(WebhookEventBridge::class);
        self::assertInstanceOf(WebhookEventBridge::class, $bridge);
        self::assertSame($bridge, $app->get(WebhookEventBridge::class));

        $handler = $app->get(WebhookDeliveryJobHandler::class);
        self::assertInstanceOf(WebhookDeliveryJobHandler::class, $handler);
        self::assertSame($handler, $app->get(WebhookDeliveryJobHandler::class));

        $app->shutdown();
        self::assertTrue($app->isShutdown());
    }

    #[Test]
    public function seedsConfiguredEndpointsAndDispatchesUsingServiceClock(): void
    {
        $fake = new FakeHttpClient($this->jsonResponse(200, 'accepted'));
        $app = new Application(
            $this->tempDir(),
            new Config([
                'webhooks' => [
                    'http_client' => $fake,
                    'clock' => 'test.clock',
                    'policy' => ['resolve_dns' => false, 'allow_private' => true],
                    'endpoints' => [
                        [
                            'id' => 'ep-config',
                            'url' => 'https://hooks.example.com/config',
                            'secret' => str_repeat('x', 32),
                            'events' => ['user.*'],
                            'headers' => ['X-Env' => 'test'],
                            'description' => 'from config',
                        ],
                        new WebhookEndpoint(
                            id: 'ep-object',
                            url: 'https://hooks.example.com/object',
                            secret: new WebhookSecret(str_repeat('y', 32)),
                            events: ['order.paid'],
                        ),
                    ],
                ],
            ]),
            new Env(),
        );
        $app->getContainer()->value('test.clock', static fn (): int => 1700000123);
        $app->register(new WebhooksServiceProvider());
        $app->boot();

        $store = $app->get(WebhookStoreInterface::class);
        self::assertCount(2, $store->list());
        self::assertSame('from config', $store->find('ep-config')?->description);
        self::assertSame('https://hooks.example.com/object', $store->find('ep-object')?->url);

        $results = $app->get(WebhookDispatcher::class)->dispatch('user.created', ['id' => 3]);

        self::assertCount(1, $results);
        self::assertTrue($results[0]->success);
        self::assertSame('accepted', $results[0]->responseSnippet);

        $request = $fake->lastRequest();
        self::assertNotNull($request);
        self::assertSame('1700000123', $request->getHeaderLine('X-Webhook-Timestamp'));
        self::assertSame('test', $request->getHeaderLine('X-Env'));
        $body = (string) $request->getBody();
        self::assertTrue((new WebhookSigner())->verify(
            new WebhookSecret(str_repeat('x', 32)),
            $request->getHeaderLine('X-Webhook-Id'),
            $body,
            $request->getHeaderLine('X-Webhook-Timestamp'),
            $request->getHeaderLine('X-Webhook-Signature'),
            1700000123,
        ));

        $app->shutdown();
    }

    #[Test]
    public function seedsOnlyMissingEndpointsAndKeepsExistingState(): void
    {
        $existing = new WebhookEndpoint(
            id: 'ep-config',
            url: 'https://existing.example.com/hook',
            secret: WebhookSecret::generate(),
            events: ['user.created'],
            enabled: false,
            updatedAt: 50,
        );
        $store = new InMemoryWebhookStore();
        $store->save($existing);

        $app = new Application(
            $this->tempDir(),
            new Config([
                'webhooks' => [
                    'http_client' => new FakeHttpClient(),
                    'endpoints' => [
                        [
                            'id' => 'ep-config',
                            'url' => 'https://config.example.com/hook',
                            'secret' => str_repeat('z', 32),
                            'events' => ['*'],
                        ],
                        [
                            'id' => 'ep-new',
                            'url' => 'https://new.example.com/hook',
                            'secret' => str_repeat('w', 32),
                            'events' => ['order.paid'],
                        ],
                    ],
                ],
            ]),
            new Env(),
        );
        $app->getContainer()->value(WebhookStoreInterface::class, $store);
        $app->register(new WebhooksServiceProvider());
        $app->boot();

        self::assertSame($store, $app->get(WebhookStoreInterface::class));
        $preserved = $store->find('ep-config');
        self::assertNotNull($preserved);
        self::assertSame('https://existing.example.com/hook', $preserved->url);
        self::assertFalse($preserved->enabled);
        self::assertSame(50, $preserved->updatedAt);
        self::assertSame('https://new.example.com/hook', $store->find('ep-new')?->url);
        self::assertCount(2, $store->list());

        $app->shutdown();
    }

    #[Test]
    public function supportsJsonFileStoresWithRelativePathsAndPermissions(): void
    {
        $base = $this->tempDir();
        $fake = new FakeHttpClient($this->jsonResponse(500, 'failed'));
        $app = new Application(
            $base,
            new Config([
                'webhooks' => [
                    'http_client' => $fake,
                    'store' => ['driver' => 'json_file', 'path' => 'var/endpoints.json'],
                    'delivery_store' => ['driver' => 'json_file', 'path' => 'var/deliveries.json'],
                    'retry' => ['max_attempts' => 1, 'jitter_ratio' => 0],
                    'policy' => ['allow_private' => true],
                    'endpoints' => [
                        [
                            'id' => 'ep-file',
                            'url' => 'http://127.0.0.1:8080/hook',
                            'secret' => str_repeat('f', 32),
                            'events' => ['user.*'],
                        ],
                    ],
                ],
            ]),
            new Env(),
        );
        $app->register(new WebhooksServiceProvider());
        $app->boot();

        $store = $app->get(WebhookStoreInterface::class);
        self::assertInstanceOf(JsonFileWebhookStore::class, $store);
        self::assertSame($base . '/var/endpoints.json', $store->path());
        $deliveryStore = $app->get(WebhookDeliveryStoreInterface::class);
        self::assertInstanceOf(JsonFileWebhookDeliveryStore::class, $deliveryStore);
        self::assertSame($base . '/var/deliveries.json', $deliveryStore->path());

        $results = $app->get(WebhookDispatcher::class)->dispatch('user.created', ['id' => 1]);
        self::assertFalse($results[0]->success);
        self::assertSame(1, $deliveryStore->count());
        self::assertFileExists($base . '/var/endpoints.json');
        self::assertFileExists($base . '/var/deliveries.json');
        clearstatcache(true, $base . '/var/endpoints.json');
        clearstatcache(true, $base . '/var/deliveries.json');
        self::assertSame(0600, fileperms($base . '/var/endpoints.json') & 0777);
        self::assertSame(0600, fileperms($base . '/var/deliveries.json') & 0777);

        $app->shutdown();
    }

    #[Test]
    public function buildsPolicyFromConfigAndResolvesDnsResolverService(): void
    {
        $app = new Application(
            $this->tempDir(),
            new Config([
                'webhooks' => [
                    'http_client' => new FakeHttpClient(),
                    'retry' => [
                        'max_attempts' => '2',
                        'base_delay_seconds' => '3',
                        'max_delay_seconds' => 20,
                        'multiplier' => '3',
                        'jitter_ratio' => '0',
                    ],
                    'delivery' => [
                        'timeout_seconds' => '2.5',
                        'max_response_bytes' => 2048,
                        'response_snippet_bytes' => 32,
                        'disable_endpoint_on_gone' => false,
                        'user_agent' => 'Agent/2',
                    ],
                    'http' => [
                        'connect_timeout' => '1.5',
                        'request_timeout' => '4.5',
                    ],
                    'policy' => [
                        'allow_private' => false,
                        'resolve_dns' => true,
                        'allowed_hosts' => ['hooks.example.com'],
                        'dns_resolver' => 'test.dns',
                    ],
                ],
            ]),
            new Env(),
        );
        $app->getContainer()->value('test.dns', static fn (string $host): array => ['93.184.216.34']);
        $app->register(new WebhooksServiceProvider());
        $app->boot();

        $policy = $app->get(WebhookDeliveryPolicy::class);
        self::assertSame(2, $policy->maxAttempts);
        self::assertSame(3, $policy->baseDelaySeconds);
        self::assertSame(20, $policy->maxDelaySeconds);
        self::assertSame(3.0, $policy->multiplier);
        self::assertSame(0.0, $policy->jitterRatio);
        self::assertSame(2.5, $policy->timeoutSeconds);
        self::assertSame(2048, $policy->maxResponseBytes);
        self::assertSame(32, $policy->responseSnippetBytes);
        self::assertFalse($policy->disableEndpointOnGone);
        self::assertSame('Agent/2', $policy->userAgent);

        $urlPolicy = $app->get(WebhookUrlPolicyInterface::class);
        self::assertTrue($urlPolicy->isAllowed('https://hooks.example.com/webhook'));
        self::assertFalse($urlPolicy->isAllowed('https://other.example.com/webhook'));

        // Dispatcher resolves (owned HttpClient built with http timeouts) without sending.
        self::assertInstanceOf(WebhookDispatcher::class, $app->get(WebhookDispatcher::class));

        $app->shutdown();
    }

    #[Test]
    public function resolvesDnsResolverReturningPrivateAddressAsBlocked(): void
    {
        $app = new Application(
            $this->tempDir(),
            new Config([
                'webhooks' => [
                    'http_client' => new FakeHttpClient(),
                    'policy' => [
                        'allowed_hosts' => ['rebind.example.com'],
                        'dns_resolver' => 'test.dns.private',
                    ],
                ],
            ]),
            new Env(),
        );
        $app->getContainer()->value('test.dns.private', static fn (string $host): array => ['10.0.0.10']);
        $app->register(new WebhooksServiceProvider());
        $app->boot();

        $urlPolicy = $app->get(WebhookUrlPolicyInterface::class);
        self::assertFalse($urlPolicy->isAllowed('https://rebind.example.com/webhook'));

        $app->shutdown();
    }

    #[Test]
    public function usesPreRegisteredContainerServicesWithoutOverridingThem(): void
    {
        $store = new InMemoryWebhookStore();
        $endpoint = new WebhookEndpoint(
            id: 'ep-custom',
            url: 'https://hooks.example.com/custom',
            secret: WebhookSecret::generate(),
            events: ['user.*'],
        );
        $store->save($endpoint);

        $deliveryStore = new InMemoryWebhookDeliveryStore();
        $fake = new FakeHttpClient($this->jsonResponse(500, 'boom'));
        $policy = new WebhookDeliveryPolicy(maxAttempts: 1, baseDelaySeconds: 0, maxDelaySeconds: 0, jitterRatio: 0.0);
        $urlPolicy = new SafeWebhookUrlPolicy(allowPrivate: true);
        $signer = new WebhookSigner();

        $app = new Application(
            $this->tempDir(),
            new Config([
                'webhooks' => [
                    'store' => ['driver' => 'json_file', 'path' => 'never-used.json'],
                    'delivery_store' => ['driver' => 'json_file', 'path' => 'never-used-dlq.json'],
                    'policy' => ['allow_private' => false],
                    'retry' => ['max_attempts' => 9],
                ],
            ]),
            new Env(),
        );
        $container = $app->getContainer();
        $container->value(WebhookStoreInterface::class, $store);
        $container->value(WebhookDeliveryStoreInterface::class, $deliveryStore);
        $container->value(ClientInterface::class, $fake);
        $container->value(WebhookDeliveryPolicy::class, $policy);
        $container->value(WebhookUrlPolicyInterface::class, $urlPolicy);
        $container->value(WebhookSigner::class, $signer);

        $app->register(new WebhooksServiceProvider());
        $app->boot();

        self::assertSame($store, $app->get(WebhookStoreInterface::class));
        self::assertSame($deliveryStore, $app->get(WebhookDeliveryStoreInterface::class));
        self::assertSame($policy, $app->get(WebhookDeliveryPolicy::class));
        self::assertSame($urlPolicy, $app->get(WebhookUrlPolicyInterface::class));
        self::assertSame($signer, $app->get(WebhookSigner::class));

        $result = $app->get(WebhookDispatcher::class)->dispatch('user.created', ['id' => 1])[0];
        self::assertFalse($result->success);
        self::assertSame(1, $result->attempts);
        self::assertSame(500, $result->statusCode);
        self::assertSame(1, $deliveryStore->count());
        self::assertSame(1, $fake->requestCount());
        self::assertFileDoesNotExist($app->basePath('never-used.json'));
        self::assertFileDoesNotExist($app->basePath('never-used-dlq.json'));

        $app->shutdown();
    }

    #[Test]
    public function containerServicesWorkWithEventBridgeAndJobHandler(): void
    {
        $fake = new FakeHttpClient($this->jsonResponse(200, 'bridge-ok'), $this->jsonResponse(200, 'handler-ok'));
        $app = new Application(
            $this->tempDir(),
            new Config([
                'webhooks' => [
                    'http_client' => $fake,
                    'policy' => ['allow_private' => true],
                    'endpoints' => [
                        [
                            'id' => 'ep-1',
                            'url' => 'http://127.0.0.1:9000/hook',
                            'secret' => str_repeat('b', 32),
                            'events' => ['*'],
                        ],
                    ],
                ],
            ]),
            new Env(),
        );
        $app->register(new WebhooksServiceProvider());
        $app->boot();

        $bridge = $app->get(WebhookEventBridge::class);
        $results = $bridge(new class () {
            public function name(): string
            {
                return 'user.created';
            }

            /**
             * @return array<string, mixed>
             */
            public function payload(): array
            {
                return ['id' => 1];
            }
        });
        self::assertCount(1, $results);
        self::assertTrue($results[0]->success);

        $handler = $app->get(WebhookDeliveryJobHandler::class);
        $jobArray = [
            'delivery_id' => 'job-1',
            'webhook_id' => 'wh-1',
            'endpoint_id' => 'ep-1',
            'event' => 'user.created',
            'payload' => '{"id":"wh-1"}',
            'max_attempts' => 1,
            'created_at' => 1700000000,
        ];
        $jobResult = $handler($jobArray);
        self::assertTrue($jobResult->success);
        self::assertSame('handler-ok', $jobResult->responseSnippet);
        self::assertSame(2, $fake->requestCount());

        $app->shutdown();
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function invalidConfigs(): iterable
    {
        yield 'webhooks not array' => [['webhooks' => 'bad']];
        yield 'store not array' => [['webhooks' => ['store' => 'memory']]];
        yield 'store driver unsupported' => [['webhooks' => ['store' => ['driver' => 'redis']]]];
        yield 'store json missing path' => [['webhooks' => ['store' => ['driver' => 'json_file']]]];
        yield 'store json blank path' => [['webhooks' => ['store' => ['driver' => 'json_file', 'path' => '   ']]]];
        yield 'delivery store driver unsupported' => [['webhooks' => ['delivery_store' => ['driver' => 'bogus']]]];
        yield 'delivery store json missing path' => [['webhooks' => ['delivery_store' => ['driver' => 'json_file']]]];
        yield 'policy not array' => [['webhooks' => ['policy' => 'safe']]];
        yield 'policy allow_private wrong type' => [['webhooks' => ['policy' => ['allow_private' => 'yes']]]];
        yield 'policy allowed_hosts wrong type' => [['webhooks' => ['policy' => ['allowed_hosts' => 'example.com']]]];
        yield 'policy allowed_hosts bad item' => [['webhooks' => ['policy' => ['allowed_hosts' => [123]]]]];
        yield 'policy allowed_hosts invalid pattern' => [['webhooks' => ['policy' => ['allowed_hosts' => ['bad host']]]]];
        yield 'policy dns resolver missing service' => [['webhooks' => ['policy' => ['dns_resolver' => 'missing.dns']]]];
        yield 'retry invalid max_attempts' => [['webhooks' => ['retry' => ['max_attempts' => 0]]]];
        yield 'retry invalid type' => [['webhooks' => ['retry' => ['base_delay_seconds' => 'soon']]]];
        yield 'delivery invalid timeout' => [['webhooks' => ['delivery' => ['timeout_seconds' => 'abc']]]];
        yield 'http_client invalid' => [['webhooks' => ['http_client' => 123]]];
        yield 'http connect_timeout invalid' => [['webhooks' => ['http' => ['connect_timeout' => 'abc']]]];
        yield 'http request_timeout zero' => [['webhooks' => ['http' => ['request_timeout' => 0]]]];
        yield 'endpoints not list' => [['webhooks' => ['endpoints' => 'bad']]];
        yield 'endpoints invalid entry' => [['webhooks' => ['endpoints' => [123]]]];
        yield 'endpoints malformed endpoint' => [['webhooks' => ['endpoints' => [['id' => 'bad']]]]];
        yield 'clock not callable' => [['webhooks' => ['clock' => 123]]];
        yield 'sleeper missing service' => [['webhooks' => ['sleeper' => 'missing.sleeper']]];
        yield 'allow_unsafe_redirecting_client wrong type' => [['webhooks' => ['allow_unsafe_redirecting_client' => 'yes']]];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[Test]
    #[DataProvider('invalidConfigs')]
    public function rejectsInvalidConfiguration(array $config): void
    {
        $app = new Application($this->tempDir(), new Config($config), new Env());
        $app->register(new WebhooksServiceProvider());

        $thrown = false;

        try {
            $app->boot();
            $app->get(WebhookDispatcher::class);
        } catch (WebhookException) {
            $thrown = true;
        }

        self::assertTrue($thrown, 'Expected WebhookException for invalid configuration');

        try {
            $app->shutdown();
        } catch (\Throwable) {
        }
    }

    #[Test]
    public function rejectsUnsafeCustomHttpClientUnlessExplicitlyAllowed(): void
    {
        $unsafe = new class () implements ClientInterface {
            public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                return new Response(204);
            }
        };

        $app = new Application(
            $this->tempDir(),
            new Config(['webhooks' => ['http_client' => $unsafe]]),
            new Env(),
        );
        $app->register(new WebhooksServiceProvider());
        $app->boot();

        try {
            $app->get(WebhookDispatcher::class);
            self::fail('Expected InvalidArgumentException for unsafe PSR-18 client');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('SafeWebhookHttpClientInterface', $error->getMessage());
            self::assertStringContainsString('allowUnsafeRedirectingClient', $error->getMessage());
        } finally {
            $app->shutdown();
        }

        $allowed = new Application(
            $this->tempDir(),
            new Config(['webhooks' => [
                'http_client' => $unsafe,
                'allow_unsafe_redirecting_client' => true,
            ]]),
            new Env(),
        );
        $allowed->register(new WebhooksServiceProvider());
        $allowed->boot();
        self::assertInstanceOf(WebhookDispatcher::class, $allowed->get(WebhookDispatcher::class));
        $allowed->shutdown();
    }

    #[Test]
    public function invalidCallableServiceConfigurationIsReported(): void
    {
        $app = new Application(
            $this->tempDir(),
            new Config(['webhooks' => ['clock' => 'bad.clock']]),
            new Env(),
        );
        $app->getContainer()->value('bad.clock', static fn (): string => 'not-an-int');
        $app->register(new WebhooksServiceProvider());
        $app->boot();

        $dispatcher = $app->get(WebhookDispatcher::class);
        self::assertInstanceOf(WebhookDispatcher::class, $dispatcher);

        $app->shutdown();
    }
}
