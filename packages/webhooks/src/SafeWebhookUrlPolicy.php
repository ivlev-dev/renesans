<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use Closure;
use InvalidArgumentException;
use Renesans\Webhooks\Exception\InvalidWebhookEndpointException;
use Renesans\Webhooks\Exception\WebhookUrlBlockedException;
use Throwable;

final class SafeWebhookUrlPolicy implements WebhookUrlPolicyInterface, WebhookAddressPolicyInterface
{
    /**
     * Special-purpose, private, loopback, link-local, CGNAT, multicast and reserved IPv4 ranges.
     *
     * @var list<string>
     */
    private const array BLOCKED_IPV4_CIDRS = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.88.99.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
    ];

    /**
     * Unspecified, loopback, IPv4-mapped/compatible, NAT64, discard, documentation, transition,
     * unique-local, link-local, site-local and multicast IPv6 ranges.
     *
     * @var list<string>
     */
    private const array BLOCKED_IPV6_CIDRS = [
        '::/96',
        '::ffff:0:0/96',
        '64:ff9b::/96',
        '64:ff9b:1::/48',
        '100::/64',
        '2001::/32',
        '2001:2::/48',
        '2001:10::/28',
        '2001:20::/28',
        '2001:db8::/32',
        '2002::/16',
        '3fff::/20',
        'fc00::/7',
        'fe80::/10',
        'fec0::/10',
        'ff00::/8',
    ];

    /**
     * @var list<string>
     */
    private const array BLOCKED_HOSTNAMES = [
        'localhost',
        'metadata',
        'metadata.goog',
        'metadata.google.internal',
        'instance-data',
    ];

    /** @var list<string> */
    private readonly array $allowedHosts;

    /** @var Closure(string): iterable<mixed>|null */
    private readonly ?Closure $dnsResolver;

    /**
     * @param array<array-key, mixed> $allowedHosts Optional host allowlist (`example.com`, `*.example.com`).
     * @param (callable(string): iterable<mixed>)|null $dnsResolver Custom DNS resolver, mainly for tests.
     */
    public function __construct(
        private readonly bool $allowPrivate = false,
        array $allowedHosts = [],
        private readonly bool $resolveDns = true,
        ?callable $dnsResolver = null,
    ) {
        $normalized = [];

        foreach ($allowedHosts as $host) {
            if (!is_string($host) || trim($host) === '') {
                throw new InvalidArgumentException('Allowed webhook hosts must be non-empty strings');
            }

            $trimmed = strtolower(rtrim(trim($host), '.'));

            if (str_starts_with($trimmed, '*.')) {
                $suffix = substr($trimmed, 2);

                if (!self::isValidHostname($suffix)) {
                    throw new InvalidArgumentException('Invalid allowed webhook host pattern: ' . $host);
                }

                $normalized[] = '*.' . $suffix;

                continue;
            }

            $unbracketed = trim($trimmed, '[]');

            if (filter_var($unbracketed, FILTER_VALIDATE_IP) === false && !self::isValidHostname($unbracketed)) {
                throw new InvalidArgumentException('Invalid allowed webhook host: ' . $host);
            }

            $normalized[] = $unbracketed;
        }

        $this->allowedHosts = $normalized;

        if ($dnsResolver !== null) {
            $resolver = Closure::fromCallable($dnsResolver);
            /** @var Closure(string): iterable<mixed> $resolver */
            $this->dnsResolver = $resolver;
        } else {
            $this->dnsResolver = null;
        }
    }

    public function assertAllowed(string $url): void
    {
        try {
            $normalizedUrl = WebhookEndpoint::normalizeUrl($url);
        } catch (InvalidWebhookEndpointException $error) {
            throw new WebhookUrlBlockedException('Invalid webhook URL: ' . $error->getMessage(), 0, $error);
        }

        $parts = parse_url($normalizedUrl);

        if (!is_array($parts)) {
            throw new WebhookUrlBlockedException('Invalid webhook URL');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new WebhookUrlBlockedException('Webhook URL scheme must be http or https');
        }

        $host = (string) ($parts['host'] ?? '');

        if ($host === '') {
            throw new WebhookUrlBlockedException('Webhook URL must include a host');
        }

        $hostname = strtolower(trim($host, '[]'));

        if ($this->allowedHosts !== [] && !self::hostInAllowlist($hostname, $this->allowedHosts)) {
            throw new WebhookUrlBlockedException(sprintf("Webhook host '%s' is not in the allowlist", $hostname));
        }

        if ($this->allowPrivate) {
            return;
        }

        if (filter_var($hostname, FILTER_VALIDATE_IP) !== false) {
            self::assertPublicIp($hostname);

            return;
        }

        if (preg_match('/^[0-9]+(?:\.[0-9]+)*$/D', $hostname) === 1) {
            throw new WebhookUrlBlockedException(sprintf("Webhook host '%s' uses an ambiguous numeric form", $hostname));
        }

        foreach (self::BLOCKED_HOSTNAMES as $blockedHost) {
            if ($hostname === $blockedHost) {
                throw new WebhookUrlBlockedException(sprintf("Webhook host '%s' is blocked", $hostname));
            }
        }

        if (str_ends_with($hostname, '.localhost') || str_ends_with($hostname, '.local')) {
            throw new WebhookUrlBlockedException(sprintf("Webhook host '%s' is blocked", $hostname));
        }

        if (!$this->resolveDns) {
            return;
        }

        $addresses = $this->resolve($hostname);

        if ($addresses === []) {
            throw new WebhookUrlBlockedException(sprintf("Webhook host '%s' could not be resolved", $hostname));
        }

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                throw new WebhookUrlBlockedException(sprintf("Webhook host '%s' resolved to an invalid address", $hostname));
            }

            self::assertPublicIp($address);
        }
    }

    public function isAllowed(string $url): bool
    {
        try {
            $this->assertAllowed($url);

            return true;
        } catch (WebhookUrlBlockedException) {
            return false;
        }
    }

    public function isAddressAllowed(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if ($this->allowPrivate) {
            return true;
        }

        try {
            self::assertPublicIp($ip);

            return true;
        } catch (WebhookUrlBlockedException) {
            return false;
        }
    }

    /**
     * @return list<string>
     */
    private function resolve(string $hostname): array
    {
        if ($this->dnsResolver !== null) {
            try {
                $resolved = ($this->dnsResolver)($hostname);
            } catch (Throwable $error) {
                throw new WebhookUrlBlockedException(
                    sprintf("Webhook host '%s' DNS resolution failed", $hostname),
                    0,
                    $error,
                );
            }

            $addresses = [];

            foreach ($resolved as $address) {
                if (!is_string($address)) {
                    throw new WebhookUrlBlockedException(
                        sprintf("Webhook host '%s' DNS resolver returned a non-string address", $hostname),
                    );
                }

                $addresses[] = $address;
            }

            return array_values(array_unique($addresses));
        }

        return self::systemResolve($hostname);
    }

    /**
     * @return list<string>
     */
    private static function systemResolve(string $hostname): array
    {
        $addresses = [];
        // Unresolvable host is expected input; failure is reported via false/empty result.
        $records = @dns_get_record($hostname, DNS_A | DNS_AAAA);

        if (is_array($records)) {
            foreach ($records as $record) {
                $ip = $record['ip'] ?? null;

                if (is_string($ip)) {
                    $addresses[] = $ip;
                }

                $ipv6 = $record['ipv6'] ?? null;

                if (is_string($ipv6)) {
                    $addresses[] = $ipv6;
                }
            }
        }

        if ($addresses === []) {
            // Unresolvable host is expected input; failure is reported via false/empty result.
            $ipv4 = @gethostbynamel($hostname);

            if (is_array($ipv4)) {
                foreach ($ipv4 as $ip) {
                    $addresses[] = $ip;
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    private static function assertPublicIp(string $ip): void
    {
        $packed = inet_pton($ip);

        if ($packed === false) {
            throw new WebhookUrlBlockedException('Webhook URL resolved to an invalid IP address');
        }

        $cidrs = strlen($packed) === 4 ? self::BLOCKED_IPV4_CIDRS : self::BLOCKED_IPV6_CIDRS;
        $length = strlen($packed);

        foreach ($cidrs as $cidr) {
            if (self::inCidr($packed, $cidr)) {
                throw new WebhookUrlBlockedException(sprintf(
                    'Webhook URL resolves to blocked address %s (matches %s)',
                    $ip,
                    $cidr,
                ));
            }
        }

        if ($length !== 4 && $length !== 16) {
            throw new WebhookUrlBlockedException('Webhook URL resolved to an invalid IP address');
        }
    }

    private static function inCidr(string $packed, string $cidr): bool
    {
        $separator = strpos($cidr, '/');

        if ($separator === false) {
            return false;
        }

        $network = substr($cidr, 0, $separator);
        $bits = (int) substr($cidr, $separator + 1);
        $packedNetwork = inet_pton($network);

        if ($packedNetwork === false || strlen($packedNetwork) !== strlen($packed)) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        $remainingBits = $bits % 8;

        if ($fullBytes > 0 && substr($packed, 0, $fullBytes) !== substr($packedNetwork, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
        $offset = $fullBytes;

        return (ord($packed[$offset]) & $mask) === (ord($packedNetwork[$offset]) & $mask);
    }

    /**
     * @param list<string> $allowedHosts
     */
    private static function hostInAllowlist(string $hostname, array $allowedHosts): bool
    {
        foreach ($allowedHosts as $pattern) {
            if (str_starts_with($pattern, '*.')) {
                $suffix = substr($pattern, 1);

                if (str_ends_with($hostname, $suffix) && strlen($hostname) > strlen($suffix)) {
                    return true;
                }

                continue;
            }

            if ($hostname === $pattern) {
                return true;
            }
        }

        return false;
    }

    private static function isValidHostname(string $hostname): bool
    {
        $normalized = strtolower(rtrim($hostname, '.'));

        if ($normalized === '' || strlen($normalized) > 253) {
            return false;
        }

        foreach (explode('.', $normalized) as $label) {
            if (preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)$/', $label) !== 1) {
                return false;
            }
        }

        return true;
    }
}
