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

    public function resolve(string $host, ?int $deadline): ?string
    {
        $addresses = $this->resolveAll($host, $deadline);

        if ($addresses === null) {
            return null;
        }

        return $addresses[0] ?? null;
    }

    /**
     * @return list<string>|null
     */
    public function resolveAll(string $host, ?int $deadline): ?array
    {
        $host = trim($host);
        $unbracketed = trim($host, '[]');
        $normalized = strtolower(rtrim($unbracketed, '.'));

        if ($normalized === '') {
            return null;
        }

        if ($normalized === 'localhost' || str_ends_with($normalized, '.localhost')) {
            return [$this->validateAddress('127.0.0.1', $host)];
        }

        if (self::canonicalizeAddress($unbracketed) !== null) {
            return [$this->validateAddress($unbracketed, $host)];
        }

        if ($deadline !== null && $deadline <= hrtime(true)) {
            throw new TransportException('Connection timed out', true);
        }

        $inCoroutine = Coroutine::getCurrent() !== null;
        $client = null;

        if ($inCoroutine && ($this->options->asyncDns || $this->options->addressFilter !== null)) {
            $client = $this->getDnsClient();
        }

        if ($client !== null) {
            $addresses = $this->queryAddresses($client, $normalized, RecordType::A, $host, $deadline, true);

            if ($addresses === []) {
                $addresses = $this->queryAddresses($client, $normalized, RecordType::AAAA, $host, $deadline, true);
            } else {
                try {
                    $addresses = array_merge(
                        $addresses,
                        $this->queryAddresses($client, $normalized, RecordType::AAAA, $host, $deadline, false),
                    );
                } catch (TransportException $error) {
                    if ($error->isTimeout() && ($deadline === null || $deadline > hrtime(true))) {
                        throw $error;
                    }
                }
            }

            $canonical = [];

            foreach ($addresses as $address) {
                $value = self::canonicalizeAddress($address);

                if ($value !== null && !in_array($value, $canonical, true)) {
                    $canonical[] = $value;
                }
            }

            if ($canonical === []) {
                throw new TransportException('Failed to resolve host ' . $host . ': no address records');
            }

            return $this->validateAll($canonical, $host);
        }

        if ($this->options->addressFilter === null) {
            return null;
        }

        if ($inCoroutine) {
            throw new TransportException(
                'Synchronous DNS resolution is not available inside a coroutine for host ' . $host,
            );
        }

        $addresses = self::systemResolveAll($normalized);
        $canonical = [];

        foreach ($addresses as $address) {
            $value = self::canonicalizeAddress($address);

            if ($value !== null && !in_array($value, $canonical, true)) {
                $canonical[] = $value;
            }
        }

        if ($canonical === []) {
            throw new TransportException('Failed to resolve host ' . $host . ': no address records');
        }

        return $this->validateAll($canonical, $host);
    }

    public static function canonicalizeAddress(string $address): ?string
    {
        $address = trim($address);
        $zone = null;

        $position = strpos($address, '%');

        if ($position !== false) {
            $zone = substr($address, $position + 1);
            $address = substr($address, 0, $position);

            if ($zone === '') {
                return null;
            }
        }

        $packed = inet_pton($address);

        if ($packed === false) {
            return null;
        }

        if (
            strlen($packed) === 16
            && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff"
        ) {
            $packed = substr($packed, 12, 4);
        }

        $canonical = inet_ntop($packed);

        if ($canonical === false) {
            return null;
        }

        return $zone === null ? $canonical : $canonical . '%' . $zone;
    }

    public function close(): void
    {
        $this->dnsClient?->close();
        $this->dnsClient = null;
        $this->initialized = false;
    }

    /**
     * @param list<string> $addresses
     * @return list<string>
     */
    private function validateAll(array $addresses, string $host): array
    {
        $validated = [];

        foreach ($addresses as $address) {
            $validated[] = $this->validateAddress($address, $host);
        }

        return $validated;
    }

    private function validateAddress(string $address, string $host): string
    {
        $canonical = self::canonicalizeAddress($address);

        if ($canonical === null) {
            throw new TransportException(sprintf('Invalid address %s resolved for host %s', $address, $host));
        }

        $filter = $this->options->addressFilter;

        if ($filter === null) {
            return $canonical;
        }

        $filterAddress = $canonical;
        $zonePosition = strpos($canonical, '%');

        if ($zonePosition !== false) {
            $filterAddress = substr($canonical, 0, $zonePosition);
        }

        try {
            $allowed = $filter($filterAddress);
        } catch (\Throwable $error) {
            throw new TransportException(
                sprintf('Address %s resolved for host %s was rejected: %s', $filterAddress, $host, $error->getMessage()),
                false,
                $error,
            );
        }

        if ($allowed !== true) {
            throw new TransportException(sprintf('Address %s resolved for host %s is blocked', $filterAddress, $host));
        }

        return $canonical;
    }

    /**
     * @return list<string>
     */
    private function queryAddresses(
        DnsClient $client,
        string $name,
        RecordType $type,
        string $originalHost,
        ?int $deadline,
        bool $throwOnFailure,
    ): array {
        if (Coroutine::getCurrent() === null) {
            return [];
        }

        try {
            $response = $client->query($name, $type, null, $deadline);
        } catch (DnsTransportException $error) {
            if (!$throwOnFailure && $deadline !== null && $deadline <= hrtime(true)) {
                throw new TransportException('Connection timed out', true, $error);
            }

            if (!$throwOnFailure) {
                return [];
            }

            if ($deadline !== null && $deadline <= hrtime(true)) {
                throw new TransportException('Connection timed out', true, $error);
            }

            throw new TransportException(
                'Failed to resolve host ' . $originalHost . ': ' . $error->getMessage(),
                self::isTimeoutError($error),
                $error,
            );
        } catch (DnsException $error) {
            if (!$throwOnFailure) {
                return [];
            }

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
            if (!$throwOnFailure) {
                return [];
            }

            throw new TransportException('Failed to resolve host ' . $originalHost . ': NXDOMAIN');
        }

        if ($response->rcode !== Rcode::NOERROR->value) {
            if (!$throwOnFailure) {
                return [];
            }

            throw new TransportException(
                'Failed to resolve host ' . $originalHost . ': DNS rcode ' . $response->rcode,
            );
        }

        $typeValue = $type->value;
        $addresses = [];

        foreach ($response->answers as $record) {
            if ($record->type !== $typeValue || !is_string($record->data)) {
                continue;
            }

            if (inet_pton($record->data) !== false) {
                $addresses[] = $record->data;
            }
        }

        return $addresses;
    }

    /**
     * @return list<string>
     */
    private static function systemResolveAll(string $hostname): array
    {
        $addresses = [];
        $records = self::quietMixed(static fn (): mixed => dns_get_record($hostname, DNS_A | DNS_AAAA));

        if (is_array($records)) {
            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }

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
            $ipv4 = self::quietMixed(static fn (): mixed => gethostbynamel($hostname));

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
        $contents = self::quietMixed(static fn (): mixed => file_get_contents('/etc/resolv.conf'));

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

    private static function quietMixed(callable $operation): mixed
    {
        \set_error_handler(static function (): bool {
            return true;
        });

        try {
            return $operation();
        } finally {
            \restore_error_handler();
        }
    }
}
