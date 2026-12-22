<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use Psr\Http\Client\ClientInterface;

/**
 * Marker interface for PSR-18 clients that guarantee non-redirecting webhook delivery.
 *
 * Implementations MUST NOT follow HTTP redirects automatically: every 3xx response
 * (including its Location header) must be returned to the caller as-is, without
 * retrying or forwarding the request to another URL. WebhookDispatcher rejects
 * clients without this marker unless allowUnsafeRedirectingClient is explicitly
 * enabled for local development.
 */
interface SafeWebhookHttpClientInterface extends ClientInterface
{
}
