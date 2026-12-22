<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

use Renesans\Quic\QuicException;

final class NameConstraints
{
    public static function assertSatisfied(CertificateData $authority, CertificateData $leaf): void
    {
        $extension = $authority->extension(CertificateData::EXT_NAME_CONSTRAINTS);

        if ($extension === null) {
            return;
        }

        $constraints = self::parseConstraints($extension);
        $leafNames = self::leafNames($leaf);

        self::assertDnsNames($leafNames['dns'], $constraints['dns']);
        self::assertEmailAddresses($leafNames['email'], $constraints['email']);
        self::assertUris($leafNames['uri'], $constraints['uri']);
        self::assertIpAddresses($leafNames['ip'], $constraints['ip']);
        self::assertDirectoryNames($leafNames['dirname'], $constraints['dirname']);
    }

    /**
     * @return array{
     *     dns: array{permitted: list<string>, excluded: list<string>},
     *     email: array{permitted: list<string>, excluded: list<string>},
     *     uri: array{permitted: list<string>, excluded: list<string>},
     *     ip: array{permitted: list<string>, excluded: list<string>},
     *     dirname: array{permitted: list<string>, excluded: list<string>}
     * }
     */
    private static function parseConstraints(string $der): array
    {
        $offset = 0;
        $root = Der::read($der, $offset);

        if ($root['tag'] !== 0x30 || $offset !== \strlen($der)) {
            throw new QuicException('Invalid nameConstraints extension');
        }

        $constraints = [
            'dns' => ['permitted' => [], 'excluded' => []],
            'email' => ['permitted' => [], 'excluded' => []],
            'uri' => ['permitted' => [], 'excluded' => []],
            'ip' => ['permitted' => [], 'excluded' => []],
            'dirname' => ['permitted' => [], 'excluded' => []],
        ];

        foreach (Der::children($root['value']) as $section) {
            if ($section['tag'] === 0xA0) {
                $kind = 'permitted';
            } elseif ($section['tag'] === 0xA1) {
                $kind = 'excluded';
            } else {
                continue;
            }

            foreach (Der::children($section['value']) as $subtree) {
                if ($subtree['tag'] !== 0x30) {
                    throw new QuicException('Invalid name constraint subtree');
                }

                $parts = Der::children($subtree['value']);

                if ($parts === []) {
                    throw new QuicException('Empty name constraint subtree');
                }

                foreach (\array_slice($parts, 1) as $option) {
                    if ($option['tag'] === 0x80 && Der::decodeUnsignedInt($option['value']) !== 0) {
                        throw new QuicException('Name constraint minimum distance is not supported');
                    }

                    if ($option['tag'] === 0x81) {
                        throw new QuicException('Name constraint maximum distance is not supported');
                    }
                }

                $base = $parts[0];
                $value = $base['value'];

                switch ($base['tag']) {
                    case 0x82:
                        $normalized = \strtolower(\rtrim(\trim($value), '.'));
                        if ($normalized !== '') {
                            $constraints['dns'][$kind][] = $normalized;
                        }
                        break;
                    case 0x81:
                        $normalized = \strtolower(\trim($value));
                        if ($normalized !== '') {
                            $constraints['email'][$kind][] = $normalized;
                        }
                        break;
                    case 0x86:
                        $normalized = \strtolower(\rtrim(\trim($value), '.'));
                        if ($normalized !== '') {
                            $constraints['uri'][$kind][] = $normalized;
                        }
                        break;
                    case 0x87:
                        $length = \strlen($value);
                        if (!\in_array($length, [4, 8, 16, 32], true)) {
                            throw new QuicException('Invalid IP name constraint');
                        }
                        $constraints['ip'][$kind][] = $value;
                        break;
                    case 0xA4:
                        $constraints['dirname'][$kind][] = $value;
                        break;
                    default:
                        // Unsupported general name types do not constrain supported names.
                        break;
                }
            }
        }

        return $constraints;
    }

    /**
     * @return array{dns: list<string>, email: list<string>, uri: list<string>, ip: list<string>, dirname: list<string>}
     */
    private static function leafNames(CertificateData $leaf): array
    {
        $dns = $leaf->dnsNamesFromSans();
        $email = [];
        $uri = [];
        $ip = [];
        $dirname = [$leaf->subjectDer];

        foreach ($leaf->subjectAltGeneralNames() as $generalName) {
            $value = $generalName['value'];

            switch ($generalName['tag']) {
                case 0x81:
                    $address = \strtolower(\trim($value));
                    if ($address !== '') {
                        $email[] = $address;
                    }
                    break;
                case 0x86:
                    $uri[] = \trim($value);
                    break;
                case 0x87:
                    $length = \strlen($value);
                    if ($length === 4 || $length === 16) {
                        $ip[] = $value;
                    }
                    break;
                case 0xA4:
                    $dirname[] = $value;
                    break;
            }
        }

        $subject = $leaf->parsed['subject'] ?? [];

        if (\is_array($subject)) {
            foreach ([$subject['emailAddress'] ?? null, $subject['1.2.840.113549.1.9.1'] ?? null] as $mailValue) {
                foreach (self::stringValues($mailValue) as $mail) {
                    $normalized = \strtolower(\trim($mail));

                    if ($normalized !== '') {
                        $email[] = $normalized;
                    }
                }
            }

            if ($dns === []) {
                foreach (self::stringValues($subject['CN'] ?? null) as $commonName) {
                    $normalized = \strtolower(\rtrim(\trim($commonName), '.'));

                    if ($normalized !== '') {
                        $dns[] = $normalized;
                    }
                }
            }
        }

        return [
            'dns' => \array_values(\array_unique($dns)),
            'email' => \array_values(\array_unique($email)),
            'uri' => \array_values(\array_unique($uri)),
            'ip' => \array_values(\array_unique($ip)),
            'dirname' => \array_values(\array_unique($dirname)),
        ];
    }

    /**
     * @return list<string>
     */
    private static function stringValues(mixed $value): array
    {
        if (\is_string($value)) {
            return [$value];
        }

        if (\is_array($value)) {
            $result = [];

            foreach ($value as $item) {
                if (\is_string($item)) {
                    $result[] = $item;
                }
            }

            return $result;
        }

        return [];
    }

    /**
     * @param list<string> $names
     * @param array{permitted: list<string>, excluded: list<string>} $constraints
     */
    private static function assertDnsNames(array $names, array $constraints): void
    {
        foreach ($names as $name) {
            foreach ($constraints['excluded'] as $constraint) {
                if (self::dnsConstraintMatches($constraint, $name)) {
                    throw new QuicException('Certificate DNS name violates excluded name constraint');
                }
            }

            if ($constraints['permitted'] !== []) {
                $allowed = false;

                foreach ($constraints['permitted'] as $constraint) {
                    if (self::dnsConstraintMatches($constraint, $name)) {
                        $allowed = true;
                        break;
                    }
                }

                if (!$allowed) {
                    throw new QuicException('Certificate DNS name violates permitted name constraint');
                }
            }
        }
    }

    /**
     * @param list<string> $addresses
     * @param array{permitted: list<string>, excluded: list<string>} $constraints
     */
    private static function assertEmailAddresses(array $addresses, array $constraints): void
    {
        foreach ($addresses as $address) {
            foreach ($constraints['excluded'] as $constraint) {
                if (self::emailConstraintMatches($constraint, $address)) {
                    throw new QuicException('Certificate email violates excluded name constraint');
                }
            }

            if ($constraints['permitted'] !== []) {
                $allowed = false;

                foreach ($constraints['permitted'] as $constraint) {
                    if (self::emailConstraintMatches($constraint, $address)) {
                        $allowed = true;
                        break;
                    }
                }

                if (!$allowed) {
                    throw new QuicException('Certificate email violates permitted name constraint');
                }
            }
        }
    }

    /**
     * @param list<string> $uris
     * @param array{permitted: list<string>, excluded: list<string>} $constraints
     */
    private static function assertUris(array $uris, array $constraints): void
    {
        if ($constraints['permitted'] === [] && $constraints['excluded'] === []) {
            return;
        }

        foreach ($uris as $uri) {
            $host = \parse_url($uri, \PHP_URL_HOST);
            $host = \is_string($host) ? \strtolower(\rtrim($host, '.')) : '';

            foreach ($constraints['excluded'] as $constraint) {
                if ($host !== '' && self::uriConstraintMatches($constraint, $host)) {
                    throw new QuicException('Certificate URI violates excluded name constraint');
                }
            }

            if ($constraints['permitted'] !== []) {
                $allowed = false;

                if ($host !== '') {
                    foreach ($constraints['permitted'] as $constraint) {
                        if (self::uriConstraintMatches($constraint, $host)) {
                            $allowed = true;
                            break;
                        }
                    }
                }

                if (!$allowed) {
                    throw new QuicException('Certificate URI violates permitted name constraint');
                }
            }
        }
    }

    /**
     * @param list<string> $addresses
     * @param array{permitted: list<string>, excluded: list<string>} $constraints
     */
    private static function assertIpAddresses(array $addresses, array $constraints): void
    {
        foreach ($addresses as $address) {
            foreach ($constraints['excluded'] as $constraint) {
                if (self::ipConstraintMatches($constraint, $address)) {
                    throw new QuicException('Certificate IP address violates excluded name constraint');
                }
            }

            if ($constraints['permitted'] !== []) {
                $allowed = false;

                foreach ($constraints['permitted'] as $constraint) {
                    if (self::ipConstraintMatches($constraint, $address)) {
                        $allowed = true;
                        break;
                    }
                }

                if (!$allowed) {
                    throw new QuicException('Certificate IP address violates permitted name constraint');
                }
            }
        }
    }

    /**
     * @param list<string> $directoryNames
     * @param array{permitted: list<string>, excluded: list<string>} $constraints
     */
    private static function assertDirectoryNames(array $directoryNames, array $constraints): void
    {
        if ($constraints['permitted'] === [] && $constraints['excluded'] === []) {
            return;
        }

        foreach ($directoryNames as $name) {
            foreach ($constraints['excluded'] as $constraint) {
                if (self::directoryNameConstraintMatches($constraint, $name)) {
                    throw new QuicException('Certificate directoryName violates excluded name constraint');
                }
            }

            if ($constraints['permitted'] !== []) {
                $allowed = false;

                foreach ($constraints['permitted'] as $constraint) {
                    if (self::directoryNameConstraintMatches($constraint, $name)) {
                        $allowed = true;
                        break;
                    }
                }

                if (!$allowed) {
                    throw new QuicException('Certificate directoryName violates permitted name constraint');
                }
            }
        }
    }

    private static function dnsConstraintMatches(string $constraint, string $hostname): bool
    {
        $leadingDot = \str_starts_with($constraint, '.');
        $suffix = $leadingDot ? \substr($constraint, 1) : $constraint;

        if ($suffix === '' || $hostname === '') {
            return false;
        }

        if ($leadingDot) {
            return \strlen($hostname) > \strlen($suffix) && \str_ends_with($hostname, '.' . $suffix);
        }

        return $hostname === $suffix || \str_ends_with($hostname, '.' . $suffix);
    }

    private static function emailConstraintMatches(string $constraint, string $address): bool
    {
        if ($address === '' || $constraint === '') {
            return false;
        }

        if (\str_contains($constraint, '@')) {
            return \strtolower($address) === $constraint;
        }

        $at = \strrpos($address, '@');

        if ($at === false) {
            return false;
        }

        $host = \strtolower(\substr($address, $at + 1));

        if (\str_starts_with($constraint, '.')) {
            return \strlen($host) > \strlen($constraint) && \str_ends_with($host, $constraint);
        }

        return $host === $constraint;
    }

    private static function uriConstraintMatches(string $constraint, string $host): bool
    {
        if ($constraint === '' || $host === '') {
            return false;
        }

        if (\str_starts_with($constraint, '.')) {
            return \strlen($host) > \strlen($constraint) && \str_ends_with($host, $constraint);
        }

        return $host === $constraint;
    }

    private static function ipConstraintMatches(string $constraint, string $address): bool
    {
        $addressLength = \strlen($address);

        if ($addressLength !== 4 && $addressLength !== 16) {
            return false;
        }

        if (\strlen($constraint) === $addressLength) {
            return $address === $constraint;
        }

        if (\strlen($constraint) !== $addressLength * 2) {
            return false;
        }

        $network = \substr($constraint, 0, $addressLength);
        $mask = \substr($constraint, $addressLength);

        for ($i = 0; $i < $addressLength; $i++) {
            if ((\ord($address[$i]) & \ord($mask[$i])) !== (\ord($network[$i]) & \ord($mask[$i]))) {
                return false;
            }
        }

        return true;
    }

    private static function directoryNameConstraintMatches(string $constraint, string $name): bool
    {
        return X500Name::isSubtree($constraint, $name);
    }
}
