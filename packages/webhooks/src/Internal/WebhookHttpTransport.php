<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Internal;

use Closure;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Client\HttpClient;
use Renesans\Webhooks\SafeWebhookUrlPolicy;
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
 * Custom PSR-18 clients cannot be forced to disable internal redirects by this
 * package; WebhookDispatcher rejects any 3xx response returned by such a client
 * and does not follow Location. Custom clients should disable redirects and
 * implement WebhookAddressPolicyInterface wiring (or use the default HttpClient).
 */
final class WebhookHttpTransport implements ClientInterface
{
    private readonly ClientInterface $client;

    private readonly ?HttpClient $ownedClient;

    public function __construct(ClientInterface $client, WebhookUrlPolicyInterface $urlPolicy)
    {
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
