<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\TimeoutException as CoroutineTimeoutException;
use Renesans\Dns\DnsClient;
use Renesans\Dns\DnsClientOptions;
use Renesans\Dns\Exception\DnsException;
use Renesans\Dns\Exception\TransportException as DnsTransportException;
use Renesans\Dns\Rcode;
use Renesans\Dns\RecordType;
use Renesans\EventLoop\EventLoop;
use Renesans\Http\Client\HttpClientOptions;

final class HostResolver
{
    private ?DnsClient $dnsClient = null;

    private bool $initialized = false;

    public function __construct(
        private readonly HttpClientOptions $options,
        private readonly EventLoop $loop,
    ) {
    }

    /**
     * Resolves a host name to an IPv4/IPv6 literal.
     *
     * When an addressFilter is configured, resolution is mandatory and the exact
     * validated address is returned so the connector can pin it (preserving the
     * original Host header and TLS SNI/peer name).
     *
     * Returns null when the host should be passed to the system resolver as-is
     * (IP literals are already validated, localhost is mapped to 127.0.0.1,
     * async DNS disabled without an address filter, or no nameserver available).
     */
    public function resolve(string $host, ?int $deadline): ?string
    {
        $host = trim($host);
        $unbracketed = trim($host, '[]');
        $normalized = strtolower(rtrim($unbracketed, '.'));

        if ($normalized === '') {
            return null;
        }

        if ($normalized === 'localhost' || str_ends_with($normalized, '.localhost')) {
            return $this->validateAddress('127.0.0.1', $host);
        }

        if (inet_pton($unbracketed) !== false) {
            return $this->validateAddress($unbracketed, $host);
        }

        if ($deadline !== null && $deadline <= hrtime(true)) {
            throw new TransportException('Connection timed out', true);
        }

        $client = null;

        if ($this->options->asyncDns && Coroutine::getCurrent() !== null) {
            $client = $this->getDnsClient();
        }

        if ($client !== null) {
            $address = $this->queryAddress($client, $normalized, RecordType::A, $host, $deadline);

            if ($address !== null) {
                return $this->validateAddress($address, $host);
            }

            $address = $this->queryAddress($client, $normalized, RecordType::AAAA, $host, $deadline);

            if ($address !== null) {
                return $this->validateAddress($address, $host);
            }

            throw new TransportException('Failed to resolve host ' . $host . ': no address records');
        }

        if ($this->options->addressFilter === null) {
            return null;
        }

        $addresses = self::systemResolveAll($normalized);

        if ($addresses === []) {
            throw new TransportException('Failed to resolve host ' . $host . ': no address records');
        }

        $first = $this->validateAddress($addresses[0], $host);

        foreach (\array_slice($addresses, 1) as $address) {
            $this->validateAddress($address, $host);
        }

        return $first;
    }

    public function close(): void
    {
        $this->dnsClient?->close();
        $this->dnsClient = null;
        $this->initialized = false;
    }

    private function validateAddress(string $address, string $host): string
    {
        $filter = $this->options->addressFilter;

        if ($filter === null) {
            return $address;
        }

        try {
            $allowed = $filter($address);
        } catch (\Throwable $error) {
            throw new TransportException(
                sprintf('Address %s resolved for host %s was rejected: %s', $address, $host, $error->getMessage()),
                false,
                $error,
            );
        }

        if ($allowed !== true) {
            throw new TransportException(sprintf('Address %s resolved for host %s is blocked', $address, $host));
        }

        return $address;
    }

    private function queryAddress(
        DnsClient $client,
        string $name,
        RecordType $type,
        string $originalHost,
        ?int $deadline,
    ): ?string {
        if (Coroutine::getCurrent() === null) {
            return null;
        }

        try {
            $response = $client->query($name, $type, null, $deadline);
        } catch (DnsTransportException $error) {
            if ($deadline !== null && $deadline <= hrtime(true)) {
                throw new TransportException('Connection timed out', true, $error);
            }

            throw new TransportException(
                'Failed to resolve host ' . $originalHost . ': ' . $error->getMessage(),
                self::isTimeoutError($error),
                $error,
            );
        } catch (DnsException $error) {
            throw new TransportException(
                'Failed to resolve host ' . $originalHost . ': ' . $error->getMessage(),
                false,
                $error,
            );
        }

        if ($deadline !== null && $deadline <= hrtime(true)) {
            throw new TransportException('Connection timed out', true);
        }

        if ($response->rcode === Rcode::NXDOMAIN->value) {
            throw new TransportException('Failed to resolve host ' . $originalHost . ': NXDOMAIN');
        }

        if ($response->rcode !== Rcode::NOERROR->value) {
            throw new TransportException(
                'Failed to resolve host ' . $originalHost . ': DNS rcode ' . $response->rcode,
            );
        }

        $typeValue = $type->value;

        foreach ($response->answers as $record) {
            if ($record->type !== $typeValue || !is_string($record->data)) {
                continue;
            }

            if (inet_pton($record->data) !== false) {
                return $record->data;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function systemResolveAll(string $hostname): array
    {
        $addresses = [];
        // Unresolvable host is expected input; failure is reported via false/empty result.
        $records = @dns_get_record($hostname, DNS_A | DNS_AAAA);

        if (is_array($records)) {
            foreach ($records as $record) {
                $ip = $record['ip'] ?? null;

                if (is_string($ip) && inet_pton($ip) !== false) {
                    $addresses[] = $ip;
                }

                $ipv6 = $record['ipv6'] ?? null;

                if (is_string($ipv6) && inet_pton($ipv6) !== false) {
                    $addresses[] = $ipv6;
                }
            }
        }

        if ($addresses === []) {
            // Unresolvable host is expected input; failure is reported via false/empty result.
            $ipv4 = @gethostbynamel($hostname);

            if (is_array($ipv4)) {
                foreach ($ipv4 as $ip) {
                    if (inet_pton($ip) !== false) {
                        $addresses[] = $ip;
                    }
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    private function getDnsClient(): ?DnsClient
    {
        if ($this->initialized) {
            return $this->dnsClient;
        }

        $this->initialized = true;
        $candidates = $this->options->dnsNameserver !== null
            ? [$this->options->dnsNameserver]
            : self::systemNameservers();

        foreach ($candidates as $nameserver) {
            try {
                $this->dnsClient = new DnsClient(
                    $nameserver,
                    new DnsClientOptions(timeout: $this->options->dnsTimeout),
                    $this->loop,
                );

                return $this->dnsClient;
            } catch (\InvalidArgumentException) {
                continue;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function systemNameservers(): array
    {
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $contents = @file_get_contents('/etc/resolv.conf');

        if (!is_string($contents) || $contents === '') {
            return [];
        }

        $matches = [];
        preg_match_all('/^\s*nameserver\s+(\S+)/m', $contents, $matches);
        $servers = [];

        foreach ($matches[1] as $server) {
            $servers[] = $server;
        }

        return $servers;
    }

    private static function isTimeoutError(\Throwable $error): bool
    {
        $current = $error;

        while ($current !== null) {
            if ($current instanceof CoroutineTimeoutException) {
                return true;
            }

            if (str_contains(strtolower($current->getMessage()), 'timed out')) {
                return true;
            }

            $current = $current->getPrevious();
        }

        return false;
    }
}
