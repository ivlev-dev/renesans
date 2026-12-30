<?php

declare(strict_types=1);

namespace Renesans\RateLimit;

use Psr\Http\Message\ServerRequestInterface;
use Renesans\Security\ClientIpResolver;
use Renesans\Security\InvalidProxyException;
use Renesans\Security\TrustedProxies;

final class ClientIpKeyResolver implements RateLimitKeyResolverInterface
{
    private const string UNKNOWN = 'unknown';

    private readonly ClientIpResolver $resolver;

    /**
     * @param array<array-key, mixed> $trustedProxies
     */
    public function __construct(
        array $trustedProxies = [],
        string $headerMode = ClientIpResolver::HEADER_STRICT,
    ) {
        try {
            $this->resolver = new ClientIpResolver(
                new TrustedProxies($trustedProxies),
                $headerMode,
            );
        } catch (InvalidProxyException|\InvalidArgumentException $exception) {
            throw new InvalidRateLimitException(
                'Trusted proxy address must be a valid IP address or CIDR range',
                0,
                $exception,
            );
        }
    }

    public function resolve(ServerRequestInterface $request): string
    {
        $ip = $this->resolver->clientIp($request);

        return $ip === ClientIpResolver::UNKNOWN ? self::UNKNOWN : $ip;
    }
}
