<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

/**
 * Default revocation fetcher for CRL distribution points and OCSP responder URLs.
 * Only http(s) and file schemes are supported; callers may substitute any callable.
 */
final class RevocationFetcher
{
    public function __construct(private readonly float $timeout = 5.0)
    {
    }

    public static function http(float $timeout = 5.0): self
    {
        return new self($timeout);
    }

    public function __invoke(string $url): ?string
    {
        return $this->fetch($url);
    }

    public function fetch(string $url): ?string
    {
        $scheme = \parse_url($url, \PHP_URL_SCHEME);

        if (!\is_string($scheme) || !\in_array(\strtolower($scheme), ['http', 'https', 'file'], true)) {
            return null;
        }

        $context = \stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $this->timeout,
                'follow_location' => 1,
                'max_redirects' => 5,
                'ignore_errors' => false,
                'header' => "User-Agent: Renesans-QUIC-RevocationFetcher\r\n",
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $data = @\file_get_contents($url, false, $context);

        return $data === false ? null : $data;
    }
}
