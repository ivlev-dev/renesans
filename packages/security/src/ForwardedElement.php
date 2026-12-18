<?php

declare(strict_types=1);

namespace Renesans\Security;

use Renesans\Security\Internal\Host;
use Renesans\Security\Internal\IpAddress;

final readonly class ForwardedElement
{
    public ?string $for;

    public ?string $by;

    public ?string $proto;

    public ?string $host;

    private ?string $forIp;

    private ?int $forPort;

    private ?string $byIp;

    private ?int $byPort;

    public function __construct(
        ?string $for = null,
        ?string $by = null,
        ?string $proto = null,
        ?string $host = null,
    ) {
        $normalizedHost = $host === null ? null : Host::normalize($host);

        if ($host !== null && $normalizedHost === null) {
            throw new ForwardedHeaderException('Invalid Forwarded host value.');
        }

        $this->for = $for === null ? null : self::normalizeNode($for, 'for');
        $this->by = $by === null ? null : self::normalizeNode($by, 'by');
        $this->proto = $proto === null ? null : self::normalizeProto($proto);
        $this->host = $normalizedHost;

        $forNode = $this->for === null ? null : IpAddress::parseNode($this->for);
        $this->forIp = $forNode === null ? null : $forNode['ip'];
        $this->forPort = $forNode === null ? null : $forNode['port'];

        $byNode = $this->by === null ? null : IpAddress::parseNode($this->by);
        $this->byIp = $byNode === null ? null : $byNode['ip'];
        $this->byPort = $byNode === null ? null : $byNode['port'];
    }

    public function forIp(): ?string
    {
        return $this->forIp;
    }

    public function forPort(): ?int
    {
        return $this->forPort;
    }

    public function byIp(): ?string
    {
        return $this->byIp;
    }

    public function byPort(): ?int
    {
        return $this->byPort;
    }

    private static function normalizeNode(string $value, string $name): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new ForwardedHeaderException('Forwarded ' . $name . ' value contains control characters.');
        }

        $normalized = IpAddress::normalizeNode($value);

        if ($normalized === null) {
            throw new ForwardedHeaderException('Invalid Forwarded ' . $name . ' value.');
        }

        return $normalized;
    }

    private static function normalizeProto(string $value): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new ForwardedHeaderException('Forwarded proto value contains control characters.');
        }

        $value = trim($value);

        if (preg_match('/^[A-Za-z][A-Za-z0-9+.-]*$/', $value) !== 1) {
            throw new ForwardedHeaderException('Invalid Forwarded proto value.');
        }

        return strtolower($value);
    }
}
