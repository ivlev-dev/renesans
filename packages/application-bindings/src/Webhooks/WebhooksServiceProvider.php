<?php

declare(strict_types=1);

namespace Renesans\Bindings\Webhooks;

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
use Renesans\Webhooks\WebhookSigner;
use Renesans\Webhooks\WebhookStoreInterface;
use Renesans\Webhooks\WebhookUrlPolicyInterface;
use Closure;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Webhooks\Exception\InvalidWebhookEndpointException;
use Renesans\Webhooks\Exception\WebhookException;
use Throwable;

final class WebhooksServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        $config = self::config($app);

        self::registerSingleton($app, WebhookSigner::class, static fn (): WebhookSigner => new WebhookSigner());

        self::registerSingleton(
            $app,
            WebhookDeliveryPolicy::class,
            static function () use ($config): WebhookDeliveryPolicy {
                $delivery = self::section($config, 'delivery');
                $retry = self::section($config, 'retry');

                try {
                    return WebhookDeliveryPolicy::fromArray($delivery + $retry);
                } catch (InvalidArgumentException $error) {
                    throw new WebhookException('Invalid webhooks delivery configuration: ' . $error->getMessage(), 0, $error);
                }
            },
        );

        self::registerSingleton(
            $app,
            WebhookStoreInterface::class,
            static function (Application $app) use ($config): WebhookStoreInterface {
                return self::buildEndpointStore($app, self::section($config, 'store'));
            },
        );

        self::registerSingleton(
            $app,
            WebhookDeliveryStoreInterface::class,
            static function (Application $app) use ($config): WebhookDeliveryStoreInterface {
                return self::buildDeliveryStore($app, self::section($config, 'delivery_store'));
            },
        );

        self::registerSingleton(
            $app,
            WebhookUrlPolicyInterface::class,
            static function (Application $app) use ($config): WebhookUrlPolicyInterface {
                return self::buildUrlPolicy($app, self::section($config, 'policy'));
            },
        );

        self::registerSingleton(
            $app,
            WebhookDispatcher::class,
            static function (Application $app) use ($config): WebhookDispatcher {
                $store = self::resolve($app, WebhookStoreInterface::class, WebhookStoreInterface::class);
                $deliveryStore = self::resolve(
                    $app,
                    WebhookDeliveryStoreInterface::class,
                    WebhookDeliveryStoreInterface::class,
                );
                $policy = self::resolve($app, WebhookDeliveryPolicy::class, WebhookDeliveryPolicy::class);
                $signer = self::resolve($app, WebhookSigner::class, WebhookSigner::class);
                $urlPolicy = self::resolve($app, WebhookUrlPolicyInterface::class, WebhookUrlPolicyInterface::class);
                $httpClient = self::resolveHttpClient($app, $config, $policy);
                $clock = self::optionalCallable($app, $config['clock'] ?? null, 'webhooks.clock');
                $sleeper = self::optionalCallable($app, $config['sleeper'] ?? null, 'webhooks.sleeper');
                $allowUnsafeRedirectingClient = self::boolOption(
                    $config,
                    'allow_unsafe_redirecting_client',
                    false,
                    'webhooks.allow_unsafe_redirecting_client',
                );

                return new WebhookDispatcher(
                    store: $store,
                    deliveryStore: $deliveryStore,
                    httpClient: $httpClient,
                    policy: $policy,
                    signer: $signer,
                    urlPolicy: $urlPolicy,
                    clock: $clock,
                    sleeper: $sleeper,
                    allowUnsafeRedirectingClient: $allowUnsafeRedirectingClient,
                );
            },
        );

        self::registerSingleton(
            $app,
            WebhookEventBridge::class,
            static function (Application $app): WebhookEventBridge {
                return new WebhookEventBridge(
                    self::resolve($app, WebhookDispatcher::class, WebhookDispatcher::class),
                );
            },
        );

        self::registerSingleton(
            $app,
            WebhookDeliveryJobHandler::class,
            static function (Application $app): WebhookDeliveryJobHandler {
                return new WebhookDeliveryJobHandler(
                    self::resolve($app, WebhookDispatcher::class, WebhookDispatcher::class),
                );
            },
        );
    }

    public function boot(Application $app): void
    {
        $config = self::config($app);
        $endpoints = $config['endpoints'] ?? [];

        if (!is_array($endpoints) || !array_is_list($endpoints)) {
            throw new WebhookException("Configuration 'webhooks.endpoints' must be a list");
        }

        if ($endpoints === []) {
            return;
        }

        $store = self::resolve($app, WebhookStoreInterface::class, WebhookStoreInterface::class);

        foreach ($endpoints as $entry) {
            if ($entry instanceof WebhookEndpoint) {
                $endpoint = $entry;
            } elseif (is_array($entry)) {
                try {
                    /** @var array<array-key, mixed> $entry */
                    $endpoint = WebhookEndpoint::fromArray($entry);
                } catch (InvalidWebhookEndpointException $error) {
                    throw new WebhookException('Invalid webhook endpoint in configuration: ' . $error->getMessage(), 0, $error);
                }
            } else {
                throw new WebhookException("Configuration 'webhooks.endpoints' entries must be arrays or WebhookEndpoint instances");
            }

            if ($store->find($endpoint->id) === null) {
                $store->save($endpoint);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function config(Application $app): array
    {
        $config = $app->getConfig()->get('webhooks');

        if ($config === null) {
            return [];
        }

        if (!is_array($config)) {
            throw new WebhookException("Configuration 'webhooks' must be an array");
        }

        /** @var array<string, mixed> $config */
        return $config;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function section(array $config, string $key): array
    {
        $value = $config[$key] ?? null;

        if ($value === null) {
            return [];
        }

        if (!is_array($value)) {
            throw new WebhookException(sprintf("Configuration 'webhooks.%s' must be an array", $key));
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $store
     */
    private static function buildEndpointStore(Application $app, array $store): WebhookStoreInterface
    {
        $driver = strtolower(self::stringOption($store, 'driver', 'memory', 'webhooks.store.driver'));

        return match ($driver) {
            'memory', 'array' => new InMemoryWebhookStore(),
            'json', 'json_file', 'file' => new JsonFileWebhookStore(
                self::pathOption($app, $store, 'webhooks.store.path'),
            ),
            default => throw new WebhookException(sprintf("Unsupported webhooks store driver '%s'", $driver)),
        };
    }

    /**
     * @param array<string, mixed> $store
     */
    private static function buildDeliveryStore(Application $app, array $store): WebhookDeliveryStoreInterface
    {
        $driver = strtolower(self::stringOption($store, 'driver', 'memory', 'webhooks.delivery_store.driver'));

        return match ($driver) {
            'memory', 'array' => new InMemoryWebhookDeliveryStore(),
            'json', 'json_file', 'file' => new JsonFileWebhookDeliveryStore(
                self::pathOption($app, $store, 'webhooks.delivery_store.path'),
            ),
            default => throw new WebhookException(sprintf("Unsupported webhooks delivery_store driver '%s'", $driver)),
        };
    }

    /**
     * @param array<string, mixed> $policy
     */
    private static function buildUrlPolicy(Application $app, array $policy): WebhookUrlPolicyInterface
    {
        $allowPrivate = self::boolOption($policy, 'allow_private', false, 'webhooks.policy.allow_private');
        $resolveDns = self::boolOption($policy, 'resolve_dns', true, 'webhooks.policy.resolve_dns');
        $allowedHosts = $policy['allowed_hosts'] ?? [];

        if (!is_array($allowedHosts) || !array_is_list($allowedHosts)) {
            throw new WebhookException("Configuration 'webhooks.policy.allowed_hosts' must be a list of host names");
        }

        $hosts = [];

        foreach ($allowedHosts as $host) {
            if (!is_string($host)) {
                throw new WebhookException("Configuration 'webhooks.policy.allowed_hosts' must contain only strings");
            }

            $hosts[] = $host;
        }

        $resolver = self::optionalCallable($app, $policy['dns_resolver'] ?? null, 'webhooks.policy.dns_resolver');

        try {
            return new SafeWebhookUrlPolicy(
                allowPrivate: $allowPrivate,
                allowedHosts: $hosts,
                resolveDns: $resolveDns,
                dnsResolver: $resolver,
            );
        } catch (InvalidArgumentException $error) {
            throw new WebhookException('Invalid webhooks URL policy configuration: ' . $error->getMessage(), 0, $error);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function resolveHttpClient(
        Application $app,
        array $config,
        WebhookDeliveryPolicy $policy,
    ): ClientInterface {
        $override = $config['http_client'] ?? null;

        if ($override !== null) {
            if ($override instanceof ClientInterface) {
                return $override;
            }

            if (is_string($override) && trim($override) !== '') {
                return self::resolve($app, trim($override), ClientInterface::class);
            }

            throw new WebhookException(
                "Configuration 'webhooks.http_client' must be a PSR-18 ClientInterface instance or service id",
            );
        }

        $container = $app->getContainer();

        if ($container->isRegistered(HttpClient::class)) {
            return self::resolve($app, HttpClient::class, ClientInterface::class);
        }

        if ($container->isRegistered(ClientInterface::class)) {
            return self::resolve($app, ClientInterface::class, ClientInterface::class);
        }

        $http = self::section($config, 'http');
        $connectTimeout = self::floatOption(
            $http,
            'connect_timeout',
            min(5.0, $policy->timeoutSeconds),
            'webhooks.http.connect_timeout',
        );
        $requestTimeout = self::floatOption(
            $http,
            'request_timeout',
            $policy->timeoutSeconds,
            'webhooks.http.request_timeout',
        );

        if ($connectTimeout < 0.0 || !is_finite($connectTimeout)) {
            throw new WebhookException("Configuration 'webhooks.http.connect_timeout' must be a non-negative finite number");
        }

        if ($requestTimeout <= 0.0 || !is_finite($requestTimeout)) {
            throw new WebhookException("Configuration 'webhooks.http.request_timeout' must be a positive finite number");
        }

        try {
            $client = new HttpClient(new HttpClientOptions(
                connectTimeout: $connectTimeout,
                requestTimeout: $requestTimeout,
                maxRedirects: 0,
                followRedirects: false,
                maxResponseBytes: $policy->maxResponseBytes,
                userAgent: $policy->userAgent,
            ));
        } catch (InvalidArgumentException $error) {
            throw new WebhookException('Invalid webhooks HTTP client configuration: ' . $error->getMessage(), 0, $error);
        }

        $app->onShutdown(static function () use ($client): void {
            $client->close();
        });

        return $client;
    }

    private static function registerSingleton(Application $app, string $id, callable $factory): void
    {
        $container = $app->getContainer();

        if ($container->isRegistered($id)) {
            return;
        }

        $container->singleton($id, $factory);
    }

    /**
     * @template T of object
     * @param class-string<T> $type
     * @return T
     */
    private static function resolve(Application $app, string $id, string $type): object
    {
        try {
            $service = $app->getContainer()->get($id);
        } catch (Throwable $error) {
            throw new WebhookException(
                sprintf("Unable to resolve webhooks service '%s': %s", $id, $error->getMessage()),
                0,
                $error,
            );
        }

        if (!$service instanceof $type) {
            throw new WebhookException(sprintf("Service '%s' must implement %s", $id, $type));
        }

        return $service;
    }

    private static function optionalCallable(Application $app, mixed $value, string $path): ?Closure
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof Closure) {
            return $value;
        }

        if (is_string($value) && trim($value) !== '') {
            $serviceId = trim($value);
            $container = $app->getContainer();

            if ($container->isRegistered($serviceId)) {
                try {
                    $resolved = $container->get($serviceId);
                } catch (Throwable $error) {
                    throw new WebhookException(
                        sprintf("Unable to resolve %s service '%s': %s", $path, $serviceId, $error->getMessage()),
                        0,
                        $error,
                    );
                }

                if (!is_callable($resolved)) {
                    throw new WebhookException(sprintf("Service '%s' configured for %s must be callable", $serviceId, $path));
                }

                return Closure::fromCallable($resolved);
            }

            if (is_callable($value)) {
                return Closure::fromCallable($value);
            }

            throw new WebhookException(sprintf("Configuration '%s' references unknown callable service '%s'", $path, $serviceId));
        }

        if (is_callable($value)) {
            return Closure::fromCallable($value);
        }

        throw new WebhookException(sprintf("Configuration '%s' must be callable, a registered callable service id or null", $path));
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function stringOption(array $config, string $key, string $default, string $path): string
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        if (!is_string($config[$key]) || trim($config[$key]) === '') {
            throw new WebhookException(sprintf("Configuration '%s' must be a non-empty string", $path));
        }

        return $config[$key];
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function boolOption(array $config, string $key, bool $default, string $path): bool
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        if (!is_bool($config[$key])) {
            throw new WebhookException(sprintf("Configuration '%s' must be a boolean", $path));
        }

        return $config[$key];
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function floatOption(array $config, string $key, float $default, string $path): float
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        throw new WebhookException(sprintf("Configuration '%s' must be numeric", $path));
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function pathOption(Application $app, array $config, string $path): string
    {
        $value = $config['path'] ?? null;

        if (!is_string($value) || trim($value) === '') {
            throw new WebhookException(sprintf("Configuration '%s' is required", $path));
        }

        $trimmed = trim($value);

        if (str_starts_with($trimmed, '/')) {
            return $trimmed;
        }

        return $app->basePath($trimmed);
    }
}
