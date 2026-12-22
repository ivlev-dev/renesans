<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

/**
 * Default revocation fetcher for CRL distribution points, AIA and OCSP responder URLs.
 * Only http(s) and file schemes are supported; callers may substitute any callable or transport.
 */
final class RevocationFetcher implements RevocationTransport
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
        if (!self::isSupportedScheme($url)) {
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

    public function fetchOcsp(string $url, string $requestDer): ?string
    {
        if (!self::isSupportedScheme($url)) {
            return null;
        }

        $scheme = \strtolower((string) \parse_url($url, \PHP_URL_SCHEME));

        if ($scheme === 'file') {
            return $this->fetch($url);
        }

        if ($requestDer === '') {
            return null;
        }

        $context = \stream_context_create([
            'http' => [
                'method' => 'POST',
                'timeout' => $this->timeout,
                'follow_location' => 1,
                'max_redirects' => 5,
                'ignore_errors' => false,
                'header' => "Content-Type: application/ocsp-request\r\n"
                    . "Accept: application/ocsp-response\r\n"
                    . 'Content-Length: ' . \strlen($requestDer) . "\r\n"
                    . "User-Agent: Renesans-QUIC-RevocationFetcher\r\n",
                'content' => $requestDer,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $data = @\file_get_contents($url, false, $context);

        if (\is_string($data) && $data !== '') {
            return $data;
        }

        return $this->fetch(\rtrim($url, '/') . '/' . \rawurlencode(\base64_encode($requestDer)));
    }

    private static function isSupportedScheme(string $url): bool
    {
        $scheme = \parse_url($url, \PHP_URL_SCHEME);

        return \is_string($scheme) && \in_array(\strtolower($scheme), ['http', 'https', 'file'], true);
    }
}
