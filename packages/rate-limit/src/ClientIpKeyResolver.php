<?php

declare(strict_types=1);

namespace Renesans\RateLimit;

use Psr\Http\Message\ServerRequestInterface;

final class ClientIpKeyResolver implements RateLimitKeyResolverInterface
{
    /**
     * @var array<string, true>
     */
    private readonly array $trustedProxies;

    /**
     * @param array<array-key, mixed> $trustedProxies
     */
    public function __construct(array $trustedProxies = [])
    {
        $normalized = [];

        foreach ($trustedProxies as $proxy) {
            if (!\is_string($proxy) || \trim($proxy) === '') {
                throw new InvalidRateLimitException('Trusted proxy address must be a non-empty string');
            }

            $normalized[\trim($proxy)] = true;
        }

        $this->trustedProxies = $normalized;
    }

    public function resolve(ServerRequestInterface $request): string
    {
        $params = $request->getServerParams();
        $remote = $params['REMOTE_ADDR'] ?? null;
        $remote = \is_string($remote) ? \trim($remote) : '';

        if ($remote === '') {
            $remote = 'unknown';
        }

        if (!isset($this->trustedProxies[$remote])) {
            return $remote;
        }

        $forwarded = $request->getHeaderLine('X-Forwarded-For');

        if ($forwarded !== '') {
            $comma = \strpos($forwarded, ',');

            if ($comma === false) {
                $candidate = \trim($forwarded);

                if ($candidate !== '') {
                    return $candidate;
                }
            } else {
                $offset = 0;

                while (true) {
                    $candidate = \trim(\substr($forwarded, $offset, $comma - $offset));

                    if ($candidate !== '') {
                        return $candidate;
                    }

                    $offset = $comma + 1;
                    $comma = \strpos($forwarded, ',', $offset);

                    if ($comma === false) {
                        $candidate = \trim(\substr($forwarded, $offset));

                        if ($candidate !== '') {
                            return $candidate;
                        }

                        break;
                    }
                }
            }
        }

        $realIp = \trim($request->getHeaderLine('X-Real-IP'));

        if ($realIp !== '') {
            return $realIp;
        }

        return $remote;
    }
}
