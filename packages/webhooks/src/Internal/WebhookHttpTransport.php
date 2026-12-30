<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Internal;

use Closure;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Client\HttpClient;
use Renesans\Webhooks\SafeWebhookHttpClientInterface;
use Renesans\Webhooks\SafeWebhookUrlPolicy;
use Renesans\Webhooks\WebhookAddressFilteringHttpClientInterface;
use Renesans\Webhooks\WebhookAddressPolicyInterface;
use Renesans\Webhooks\WebhookUrlPolicyInterface;
use Throwable;

/**
 * Wraps the configured PSR-18 client and enforces webhook transport guarantees.
 *
 * For Renesans\Http\Client\HttpClient it derives an owned client instance with
 * automatic redirects disabled and connection-time IP validation/pinning based
 * on the webhook URL policy. The IP pin keeps the original Host header and TLS
 * SNI/peer name because the connector uses the validated address only for the
 * TCP connect.
 *
 * Any other PSR-18 client must implement SafeWebhookHttpClientInterface (never
 * follow redirects internally). Clients without that marker are rejected unless
 * allowUnsafeRedirectingClient is explicitly enabled as an unsafe development
 * escape hatch; WebhookDispatcher still rejects any 3xx response returned by
 * such a client and does not follow Location.
 */
final class WebhookHttpTransport implements ClientInterface, SafeWebhookHttpClientInterface
{
    private readonly ClientInterface $client;

    private readonly ?HttpClient $ownedClient;

    public function __construct(
        ClientInterface $client,
        WebhookUrlPolicyInterface $urlPolicy,
        bool $allowUnsafeRedirectingClient = false,
    ) {
        if ($client instanceof HttpClient) {
            $filter = self::addressFilter($urlPolicy);
            $options = $client->getOptions()
                ->withRedirectsDisabled()
                ->withAddressFilter($filter);
            $owned = $client->withOptions($options);
            $this->client = $owned;
            $this->ownedClient = $owned;

            return;
        }

        if (!$client instanceof SafeWebhookHttpClientInterface && !$allowUnsafeRedirectingClient) {
            throw new InvalidArgumentException(sprintf(
                'Webhook HTTP client %s does not guarantee non-redirecting behavior; '
                . 'use Renesans\\Http\\Client\\HttpClient, implement Renesans\\Webhooks\\SafeWebhookHttpClientInterface, '
                . 'or explicitly opt in with allowUnsafeRedirectingClient: true (unsafe, development only).',
                get_debug_type($client),
            ));
        }

        if ($client instanceof WebhookAddressFilteringHttpClientInterface) {
            $filtered = $client->withAddressFilter(self::addressFilter($urlPolicy));

            if (!$filtered instanceof SafeWebhookHttpClientInterface) {
                throw new InvalidArgumentException('Webhook address-filtering client must remain a safe non-redirecting client.');
            }

            $this->client = $filtered;
            $this->ownedClient = null;

            return;
        }

        if (
            $urlPolicy instanceof SafeWebhookUrlPolicy
            && !$urlPolicy->resolvesDns()
            && !$urlPolicy->allowsPrivate()
            && !$allowUnsafeRedirectingClient
        ) {
            throw new InvalidArgumentException(
                'Custom webhook HTTP clients require DNS resolution or an explicit address filter policy when resolve_dns is disabled.',
            );
        }

        $this->client = $client;
        $this->ownedClient = null;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return $this->client->sendRequest($request);
    }

    public function getEffectiveClient(): ClientInterface
    {
        return $this->client;
    }

    public function __destruct()
    {
        if ($this->ownedClient === null) {
            return;
        }

        try {
            $this->ownedClient->close();
        } catch (Throwable) {
            // Best-effort close of the internally owned HTTP client.
        }
    }

    /**
     * @return (Closure(string): bool)
     */
    private static function addressFilter(WebhookUrlPolicyInterface $policy): Closure
    {
        if ($policy instanceof WebhookAddressPolicyInterface) {
            return static fn (string $ip): bool => $policy->isAddressAllowed($ip);
        }

        $fallback = new SafeWebhookUrlPolicy();

        return static fn (string $ip): bool => $fallback->isAddressAllowed($ip);
    }
}
