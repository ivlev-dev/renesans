<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Internal;

use Psr\Http\Client\ClientInterface;
use Renesans\Http\Client\HttpClient;
use Renesans\NetworkPolicy\IpAddressPolicy;
use Renesans\OAuth2\Client\AddressFilteringHttpClientInterface;
use Renesans\OAuth2\Client\Exception\InvalidConfigurationException;
use Renesans\OAuth2\Client\NonRedirectingHttpClientInterface;

final class HttpTransport
{
    public static function wrap(
        ClientInterface $client,
        bool $allowInsecureHttp = false,
        bool $allowUnsafeRedirectingClient = false,
    ): ClientInterface {
        if (class_exists(HttpClient::class) && $client instanceof HttpClient) {
            $options = $client->getOptions();
            $existingFilter = $options->addressFilter;
            $addressFilter = static function (string $ip) use ($existingFilter, $allowInsecureHttp): bool {
                if ($existingFilter !== null && !$existingFilter($ip)) {
                    return false;
                }

                if (IpAddressPolicy::isLoopback($ip)) {
                    return $allowInsecureHttp;
                }

                return !IpAddressPolicy::isBlocked($ip);
            };

            return $client->withOptions(
                $options->withRedirectsDisabled()->withAddressFilter($addressFilter),
            );
        }

        if (
            $client instanceof NonRedirectingHttpClientInterface
            && $client instanceof AddressFilteringHttpClientInterface
        ) {
            $addressFilter = static function (string $ip) use ($allowInsecureHttp): bool {
                if (IpAddressPolicy::isLoopback($ip)) {
                    return $allowInsecureHttp;
                }

                return !IpAddressPolicy::isBlocked($ip);
            };
            $filtered = $client->withAddressFilter($addressFilter);

            if (!$filtered instanceof NonRedirectingHttpClientInterface) {
                throw new InvalidConfigurationException(sprintf(
                    'OAuth2 HTTP client %s returned a redirecting client from withAddressFilter(); '
                    . 'the filtered client must implement %s.',
                    get_debug_type($client),
                    NonRedirectingHttpClientInterface::class,
                ));
            }

            return $filtered;
        }

        if ($allowUnsafeRedirectingClient) {
            return $client;
        }

        throw new InvalidConfigurationException(sprintf(
            'OAuth2 HTTP client %s does not guarantee non-redirecting and address-filtering behavior; '
            . 'use Renesans\\Http\\Client\\HttpClient, implement %s and %s, '
            . 'or explicitly opt in with allowUnsafeRedirectingClient: true (unsafe, development only).',
            get_debug_type($client),
            NonRedirectingHttpClientInterface::class,
            AddressFilteringHttpClientInterface::class,
        ));
    }
}
