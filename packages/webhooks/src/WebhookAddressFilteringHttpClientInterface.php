<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use Psr\Http\Client\ClientInterface;

interface WebhookAddressFilteringHttpClientInterface extends SafeWebhookHttpClientInterface
{
    /**
     * @param callable(string): bool $filter
     */
    public function withAddressFilter(callable $filter): ClientInterface;
}
