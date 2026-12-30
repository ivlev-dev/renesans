<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use Closure;
use InvalidArgumentException;
use Renesans\Coroutine\Coroutine;
use Renesans\Dns\DnsClient;
use Renesans\Dns\DnsClientOptions;
use Renesans\Dns\RecordType;
use Renesans\NetworkPolicy\IpAddressPolicy;
use Renesans\Webhooks\Exception\InvalidWebhookEndpointException;
use Renesans\Webhooks\Exception\WebhookDnsResolutionException;
use Renesans\Webhooks\Exception\WebhookUrlBlockedException;
use Throwable;

final class SafeWebhookUrlPolicy implements WebhookUrlPolicyInterface, WebhookAddressPolicyInterface
{
    /**
     * @var list<string>
     */
    private const array ALWAYS_BLOCKED_HOSTNAMES = [
        'metadata',
        'metadata.goog',
        'metadata.google.internal',
        'instance-data',
    ];

    /**
     * @var list<string>
     */
    private const array LOCAL_HOSTNAMES = [
        'localhost',
    ];

    /**
     * @var list<string>
     */
    private const array ALLOWED_PRIVATE_IPV4_RANGES = [
        '10.0.0.0/8',
        '127.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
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
        private readonly ?string $dnsNameserver = null,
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

        if (self::isAlwaysBlockedHostname($hostname)) {
            throw new WebhookUrlBlockedException(sprintf("Webhook host '%s' is blocked", $hostname));
        }

        if (filter_var($hostname, FILTER_VALIDATE_IP) !== false) {
            $this->assertIpAllowed($hostname);

            return;
        }

        if (preg_match('/^[0-9]+(?:\.[0-9]+)*$/D', $hostname) === 1) {
            throw new WebhookUrlBlockedException(sprintf("Webhook host '%s' uses an ambiguous numeric form", $hostname));
        }

        if (!$this->allowPrivate && self::isLocalBlockedHostname($hostname)) {
            throw new WebhookUrlBlockedException(sprintf("Webhook host '%s' is blocked", $hostname));
        }

        if (!$this->resolveDns) {
            return;
        }

        $addresses = $this->resolve($hostname);

        if ($addresses === []) {
            if ($this->allowPrivate) {
                return;
            }

            throw new WebhookDnsResolutionException(sprintf("Webhook host '%s' could not be resolved", $hostname));
        }

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                throw new WebhookUrlBlockedException(sprintf("Webhook host '%s' resolved to an invalid address", $hostname));
            }

            $this->assertIpAllowed($address);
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

    public function resolvesDns(): bool
    {
        return $this->resolveDns;
    }

    public function allowsPrivate(): bool
    {
        return $this->allowPrivate;
    }

    public function isAddressAllowed(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        try {
            $this->assertIpAllowed($ip);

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
            $addresses = [];

            try {
                $resolved = ($this->dnsResolver)($hostname);

                foreach ($resolved as $address) {
                    if (!is_string($address)) {
                        throw new WebhookUrlBlockedException(
                            sprintf("Webhook host '%s' DNS resolver returned a non-string address", $hostname),
                        );
                    }

                    $addresses[] = $address;
                }
            } catch (WebhookUrlBlockedException $error) {
                throw $error;
            } catch (Throwable $error) {
                throw new WebhookDnsResolutionException(
                    sprintf("Webhook host '%s' DNS resolution failed", $hostname),
                    0,
                    $error,
                );
            }

            return array_values(array_unique($addresses));
        }

        if (Coroutine::getCurrent() !== null) {
            return $this->resolveAsync($hostname);
        }

        return self::systemResolve($hostname);
    }

    /**
     * @return list<string>
     */
    private function resolveAsync(string $hostname): array
    {
        $coroutine = Coroutine::getCurrent();

        if ($coroutine === null) {
            return self::systemResolve($hostname);
        }

        $nameserver = $this->dnsNameserver ?? self::systemNameserver();

        if ($nameserver === null) {
            return [];
        }

        $client = new DnsClient(
            $nameserver,
            new DnsClientOptions(timeout: 2.0),
            $coroutine->getLoop(),
        );

        try {
            $addresses = [];
            $lastError = null;

            foreach ([RecordType::A, RecordType::AAAA] as $type) {
                try {
                    foreach ($client->resolve($hostname, $type) as $address) {
                        if ($address !== '') {
                            $addresses[] = $address;
                        }
                    }
                } catch (Throwable $error) {
                    $lastError = $error;
                }
            }

            if ($addresses === [] && $lastError !== null) {
                throw new WebhookDnsResolutionException(
                    sprintf("Webhook host '%s' DNS resolution failed", $hostname),
                    0,
                    $lastError,
                );
            }

            return array_values(array_unique($addresses));
        } finally {
            $client->close();
        }
    }

    private static function systemNameserver(): ?string
    {
        $contents = self::quietMixed(static fn (): mixed => file_get_contents('/etc/resolv.conf'));

        if (!is_string($contents) || $contents === '') {
            return null;
        }

        if (preg_match('/^\s*nameserver\s+(\S+)/m', $contents, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * @return list<string>
     */
    private static function systemResolve(string $hostname): array
    {
        $addresses = [];
        $records = self::quietMixed(static fn (): mixed => dns_get_record($hostname, DNS_A | DNS_AAAA));

        if (is_array($records)) {
            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }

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
            $ipv4 = self::quietMixed(static fn (): mixed => gethostbynamel($hostname));

            if (is_array($ipv4)) {
                foreach ($ipv4 as $ip) {
                    if (is_string($ip)) {
                        $addresses[] = $ip;
                    }
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    private static function quietMixed(callable $operation): mixed
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    private function assertIpAllowed(string $ip): void
    {
        if (!$this->allowPrivate) {
            self::assertPublicIp($ip);

            return;
        }

        if (!self::isAlwaysBlockedIp($ip)) {
            return;
        }

        $range = IpAddressPolicy::blockedRange($ip);

        throw new WebhookUrlBlockedException(sprintf(
            'Webhook URL resolves to blocked address %s (matches %s)',
            $ip,
            $range ?? 'always-blocked range',
        ));
    }

    private static function assertPublicIp(string $ip): void
    {
        $packed = inet_pton($ip);

        if ($packed === false || (strlen($packed) !== 4 && strlen($packed) !== 16)) {
            throw new WebhookUrlBlockedException('Webhook URL resolved to an invalid IP address');
        }

        $range = IpAddressPolicy::blockedRange($ip);

        if ($range !== null) {
            throw new WebhookUrlBlockedException(sprintf(
                'Webhook URL resolves to blocked address %s (matches %s)',
                $ip,
                $range,
            ));
        }
    }

    private static function isAlwaysBlockedIp(string $ip): bool
    {
        $packed = inet_pton($ip);

        if ($packed === false) {
            return true;
        }

        $length = strlen($packed);

        if ($length === 4) {
            $range = IpAddressPolicy::blockedRange($ip);

            return $range !== null && !in_array($range, self::ALLOWED_PRIVATE_IPV4_RANGES, true);
        }

        if ($length !== 16) {
            return true;
        }

        if ($packed === inet_pton('::1')) {
            return false;
        }

        $range = IpAddressPolicy::blockedRange($ip);

        if ($range === null) {
            return false;
        }

        if ($range !== 'outside 2000::/3') {
            return true;
        }

        $embeddedIpv4 = self::embeddedIpv4($packed);

        if ($embeddedIpv4 !== null) {
            return self::isAlwaysBlockedIp($embeddedIpv4);
        }

        if ((ord($packed[0]) & 0xFE) === 0xFC) {
            return $packed === inet_pton('fd00:ec2::254');
        }

        return true;
    }

    private static function embeddedIpv4(string $packed): ?string
    {
        if (strlen($packed) !== 16) {
            return null;
        }

        if (substr($packed, 0, 10) !== str_repeat("\x00", 10)) {
            return null;
        }

        $marker = substr($packed, 10, 2);

        if ($marker !== "\xFF\xFF" && $marker !== "\x00\x00") {
            return null;
        }

        $ipv4 = inet_ntop(substr($packed, 12, 4));

        return $ipv4 === false ? null : $ipv4;
    }

    private static function isAlwaysBlockedHostname(string $hostname): bool
    {
        if (in_array($hostname, self::ALWAYS_BLOCKED_HOSTNAMES, true)) {
            return true;
        }

        return str_ends_with($hostname, '.metadata.google.internal');
    }

    private static function isLocalBlockedHostname(string $hostname): bool
    {
        if (in_array($hostname, self::LOCAL_HOSTNAMES, true)) {
            return true;
        }

        return str_ends_with($hostname, '.localhost') || str_ends_with($hostname, '.local');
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
