<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

use Closure;
use Psr\Http\Client\ClientInterface;

interface AddressFilteringHttpClientInterface
{
    /**
     * @param Closure(string): bool $addressFilter
     */
    public function withAddressFilter(Closure $addressFilter): ClientInterface;
}
