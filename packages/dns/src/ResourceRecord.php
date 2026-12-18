<?php

declare(strict_types=1);

namespace Renesans\Dns;

final class ResourceRecord
{
    public readonly DnsName $name;

    public readonly int $type;

    public readonly int $class;

    public readonly int $ttl;

    public readonly mixed $data;

    public function __construct(
        DnsName|string $name,
        RecordType|int $type,
        int $ttl,
        mixed $data,
        RecordClass|int $class = RecordClass::IN,
        bool $trusted = false,
    ) {
        $this->name = $name instanceof DnsName ? $name : new DnsName($name);
        $this->type = $type instanceof RecordType ? $type->value : $type;
        $this->class = $class instanceof RecordClass ? $class->value : $class;

        if ($trusted) {
            $this->ttl = $ttl;
            $this->data = $data;

            return;
        }

        if ($this->type < 0 || $this->type > 65535) {
            throw new \InvalidArgumentException('Record type must be between 0 and 65535');
        }

        if ($this->class < 0 || $this->class > 65535) {
            throw new \InvalidArgumentException('Record class must be between 0 and 65535');
        }

        if ($ttl < 0 || $ttl > 4294967295) {
            throw new \InvalidArgumentException('Record TTL must be between 0 and 4294967295');
        }

        $this->ttl = $ttl;
        $this->data = self::normalizeData($this->type, $data);
    }

    /**
     * @internal
     */
    public static function fromTrusted(
        DnsName $name,
        int $type,
        int $ttl,
        mixed $data,
        int $class,
    ): self {
        return new self($name, $type, $ttl, $data, $class, true);
    }

    private static function normalizeData(int $type, mixed $data): mixed
    {
        return match ($type) {
            RecordType::A->value => self::normalizeIpv4($data),
            RecordType::AAAA->value => self::normalizeIpv6($data),
            RecordType::NS->value, RecordType::CNAME->value, RecordType::PTR->value => self::normalizeName($data),
            RecordType::MX->value => self::normalizeMx($data),
            RecordType::SRV->value => self::normalizeSrv($data),
            RecordType::SOA->value => self::normalizeSoa($data),
            RecordType::TXT->value => self::normalizeTxt($data),
            RecordType::CAA->value => self::normalizeCaa($data),
            default => self::normalizeRaw($data),
        };
    }

    private static function normalizeIpv4(mixed $data): string
    {
        if (!\is_string($data)) {
            throw new \InvalidArgumentException('A record data must be an IPv4 string');
        }

        $packed = @\inet_pton($data);

        if ($packed === false || \strlen($packed) !== 4) {
            throw new \InvalidArgumentException('Invalid IPv4 address for A record');
        }

        $normalized = \inet_ntop($packed);

        if ($normalized === false) {
            throw new \InvalidArgumentException('Invalid IPv4 address for A record');
        }

        return $normalized;
    }

    private static function normalizeIpv6(mixed $data): string
    {
        if (!\is_string($data)) {
            throw new \InvalidArgumentException('AAAA record data must be an IPv6 string');
        }

        $packed = @\inet_pton($data);

        if ($packed === false || \strlen($packed) !== 16) {
            throw new \InvalidArgumentException('Invalid IPv6 address for AAAA record');
        }

        $normalized = \inet_ntop($packed);

        if ($normalized === false) {
            throw new \InvalidArgumentException('Invalid IPv6 address for AAAA record');
        }

        return $normalized;
    }

    private static function normalizeName(mixed $data): DnsName
    {
        if ($data instanceof DnsName) {
            return $data;
        }

        if (!\is_string($data)) {
            throw new \InvalidArgumentException('Name record data must be a DnsName or string');
        }

        return new DnsName($data);
    }

    private static function normalizeMx(mixed $data): MxRecord
    {
        if ($data instanceof MxRecord) {
            return $data;
        }

        if (\is_array($data)) {
            $preference = $data['preference'] ?? $data[0] ?? null;
            $exchange = $data['exchange'] ?? $data[1] ?? null;

            if (\is_int($preference) && (\is_string($exchange) || $exchange instanceof DnsName)) {
                return new MxRecord($preference, $exchange);
            }
        }

        throw new \InvalidArgumentException('MX record data must be an MxRecord');
    }

    private static function normalizeSrv(mixed $data): SrvRecord
    {
        if ($data instanceof SrvRecord) {
            return $data;
        }

        if (\is_array($data)) {
            $priority = $data['priority'] ?? $data[0] ?? null;
            $weight = $data['weight'] ?? $data[1] ?? null;
            $port = $data['port'] ?? $data[2] ?? null;
            $target = $data['target'] ?? $data[3] ?? null;

            if (
                \is_int($priority)
                && \is_int($weight)
                && \is_int($port)
                && (\is_string($target) || $target instanceof DnsName)
            ) {
                return new SrvRecord($priority, $weight, $port, $target);
            }
        }

        throw new \InvalidArgumentException('SRV record data must be an SrvRecord');
    }

    private static function normalizeSoa(mixed $data): SoaRecord
    {
        if ($data instanceof SoaRecord) {
            return $data;
        }

        if (\is_array($data)) {
            $mname = $data['mname'] ?? $data[0] ?? null;
            $rname = $data['rname'] ?? $data[1] ?? null;
            $serial = $data['serial'] ?? $data[2] ?? null;
            $refresh = $data['refresh'] ?? $data[3] ?? null;
            $retry = $data['retry'] ?? $data[4] ?? null;
            $expire = $data['expire'] ?? $data[5] ?? null;
            $minimum = $data['minimum'] ?? $data[6] ?? null;

            if (
                (\is_string($mname) || $mname instanceof DnsName)
                && (\is_string($rname) || $rname instanceof DnsName)
                && \is_int($serial)
                && \is_int($refresh)
                && \is_int($retry)
                && \is_int($expire)
                && \is_int($minimum)
            ) {
                return new SoaRecord($mname, $rname, $serial, $refresh, $retry, $expire, $minimum);
            }
        }

        throw new \InvalidArgumentException('SOA record data must be a SoaRecord');
    }

    private static function normalizeTxt(mixed $data): TxtRecord
    {
        if ($data instanceof TxtRecord) {
            return $data;
        }

        if (\is_string($data)) {
            return new TxtRecord([$data]);
        }

        if (\is_array($data)) {
            return new TxtRecord($data);
        }

        throw new \InvalidArgumentException('TXT record data must be a TxtRecord, string or array of strings');
    }

    private static function normalizeCaa(mixed $data): CaaRecord
    {
        if ($data instanceof CaaRecord) {
            return $data;
        }

        if (\is_array($data)) {
            $flags = $data['flags'] ?? $data[0] ?? null;
            $tag = $data['tag'] ?? $data[1] ?? null;
            $value = $data['value'] ?? $data[2] ?? null;

            if (\is_int($flags) && \is_string($tag) && \is_string($value)) {
                return new CaaRecord($flags, $tag, $value);
            }
        }

        throw new \InvalidArgumentException('CAA record data must be a CaaRecord');
    }

    private static function normalizeRaw(mixed $data): string
    {
        if (!\is_string($data)) {
            throw new \InvalidArgumentException('Raw record data must be a string');
        }

        return $data;
    }
}
