<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

use Renesans\Quic\QuicException;

final readonly class CertificateRevocationList
{
    private const string EXT_CRL_NUMBER = '551d14';
    private const string EXT_REASON_CODE = '551d15';
    private const string EXT_DELTA_CRL_INDICATOR = '551d1b';

    /**
     * @param list<string> $revokedSerials
     * @param list<string> $removedSerials
     */
    public function __construct(
        public string $tbsRaw,
        public string $signatureAlgorithmOidHex,
        public string $signature,
        public array $revokedSerials,
        public string $issuerDer = '',
        public ?int $thisUpdate = null,
        public ?int $nextUpdate = null,
        public ?int $crlNumber = null,
        public ?int $deltaBaseCrlNumber = null,
        public array $removedSerials = [],
    ) {
    }

    public static function fromPem(string $pem): self
    {
        if (\preg_match('/-----BEGIN (?:X509 )?CRL-----\s*(.+?)\s*-----END (?:X509 )?CRL-----/s', $pem, $matches) !== 1) {
            throw new QuicException('Invalid CRL PEM');
        }

        $base64 = \preg_replace('/\s+/', '', $matches[1]);

        if (!\is_string($base64)) {
            throw new QuicException('Invalid CRL PEM');
        }

        $der = \base64_decode($base64, true);

        if ($der === false) {
            throw new QuicException('Invalid CRL PEM');
        }

        return self::fromDer($der);
    }

    public static function fromDer(string $der): self
    {
        $offset = 0;
        $root = Der::read($der, $offset);

        if ($root['tag'] !== 0x30 || $offset !== \strlen($der)) {
            throw new QuicException('Invalid CRL structure');
        }

        $parts = Der::children($root['value']);

        if (\count($parts) !== 3 || $parts[0]['tag'] !== 0x30 || $parts[1]['tag'] !== 0x30 || $parts[2]['tag'] !== 0x03) {
            throw new QuicException('Invalid CRL structure');
        }

        $algorithmParts = Der::children($parts[1]['value']);

        if ($algorithmParts === [] || $algorithmParts[0]['tag'] !== 0x06) {
            throw new QuicException('Invalid CRL signature algorithm');
        }

        $signatureValue = $parts[2]['value'];

        if ($signatureValue === '' || \ord($signatureValue[0]) !== 0) {
            throw new QuicException('Invalid CRL signature');
        }

        $signature = \substr($signatureValue, 1);
        $tbs = $parts[0];
        $tbsParts = Der::children($tbs['value']);
        $index = 0;

        if (isset($tbsParts[$index]) && $tbsParts[$index]['tag'] === 0x02) {
            $index++;
        }

        // signature AlgorithmIdentifier
        if (!isset($tbsParts[$index]) || $tbsParts[$index]['tag'] !== 0x30) {
            throw new QuicException('Invalid CRL TBS signature algorithm');
        }
        $index++;

        // issuer Name
        if (!isset($tbsParts[$index]) || $tbsParts[$index]['tag'] !== 0x30) {
            throw new QuicException('Invalid CRL issuer');
        }
        $issuerDer = $tbsParts[$index]['raw'];
        $index++;

        // thisUpdate
        if (!isset($tbsParts[$index]) || !\in_array($tbsParts[$index]['tag'], [0x17, 0x18], true)) {
            throw new QuicException('Invalid CRL thisUpdate');
        }
        $thisUpdate = Der::parseTime($tbsParts[$index]['tag'], $tbsParts[$index]['value']);
        $index++;

        // optional nextUpdate
        $nextUpdate = null;
        if (isset($tbsParts[$index]) && \in_array($tbsParts[$index]['tag'], [0x17, 0x18], true)) {
            $nextUpdate = Der::parseTime($tbsParts[$index]['tag'], $tbsParts[$index]['value']);
            $index++;
        }

        $entries = self::parseRevokedEntries($tbsParts, $index);
        $extensions = self::parseCrlExtensions($tbsParts, $index);

        return new self(
            $tbs['raw'],
            Der::oidHex($algorithmParts[0]['value']),
            $signature,
            $entries['revoked'],
            $issuerDer,
            $thisUpdate,
            $nextUpdate,
            $extensions['crlNumber'],
            $extensions['deltaBaseCrlNumber'],
            $entries['removed'],
        );
    }

    /**
     * @param list<array{tag: int, value: string, raw: string, next: int}> $tbsParts
     * @return array{revoked: list<string>, removed: list<string>}
     */
    private static function parseRevokedEntries(array $tbsParts, int &$index): array
    {
        $revoked = [];
        $removed = [];

        if (!isset($tbsParts[$index]) || $tbsParts[$index]['tag'] !== 0x30) {
            return ['revoked' => $revoked, 'removed' => $removed];
        }

        foreach (Der::children($tbsParts[$index]['value']) as $entry) {
            if ($entry['tag'] !== 0x30) {
                continue;
            }

            $entryParts = Der::children($entry['value']);

            if (!isset($entryParts[0]) || $entryParts[0]['tag'] !== 0x02) {
                continue;
            }

            $serial = Der::normalizeSerialHex($entryParts[0]['value']);
            $reason = self::parseRevocationReason($entryParts);

            if ($reason === 8) {
                $removed[] = $serial;
            } else {
                $revoked[] = $serial;
            }
        }

        $index++;

        return ['revoked' => $revoked, 'removed' => $removed];
    }

    /**
     * @param list<array{tag: int, value: string, raw: string, next: int}> $entryParts
     */
    private static function parseRevocationReason(array $entryParts): ?int
    {
        if (!isset($entryParts[2]) || $entryParts[2]['tag'] !== 0x30) {
            return null;
        }

        $entryExtensions = self::parseExtensionsSequence($entryParts[2]['value']);
        $reasonValue = $entryExtensions[self::EXT_REASON_CODE] ?? null;

        if ($reasonValue === null) {
            return null;
        }

        $reasonOffset = 0;
        $reasonDer = Der::read($reasonValue, $reasonOffset);

        return $reasonDer['tag'] === 0x0A ? Der::decodeUnsignedInt($reasonDer['value']) : null;
    }

    /**
     * @param list<array{tag: int, value: string, raw: string, next: int}> $tbsParts
     * @return array{crlNumber: ?int, deltaBaseCrlNumber: ?int}
     */
    private static function parseCrlExtensions(array $tbsParts, int $index): array
    {
        $crlNumber = null;
        $deltaBaseCrlNumber = null;

        if (!isset($tbsParts[$index]) || $tbsParts[$index]['tag'] !== 0xA0) {
            return ['crlNumber' => null, 'deltaBaseCrlNumber' => null];
        }

        $wrapper = Der::children($tbsParts[$index]['value']);

        if (\count($wrapper) !== 1 || $wrapper[0]['tag'] !== 0x30) {
            return ['crlNumber' => null, 'deltaBaseCrlNumber' => null];
        }

        $extensions = self::parseExtensionsSequence($wrapper[0]['value']);

        if (isset($extensions[self::EXT_CRL_NUMBER])) {
            $numberOffset = 0;
            $numberDer = Der::read($extensions[self::EXT_CRL_NUMBER], $numberOffset);

            if ($numberDer['tag'] !== 0x02) {
                throw new QuicException('Invalid CRL number');
            }

            $crlNumber = Der::decodeUnsignedInt($numberDer['value']);
        }

        if (isset($extensions[self::EXT_DELTA_CRL_INDICATOR])) {
            $baseOffset = 0;
            $baseDer = Der::read($extensions[self::EXT_DELTA_CRL_INDICATOR], $baseOffset);

            if ($baseDer['tag'] !== 0x02) {
                throw new QuicException('Invalid delta CRL indicator');
            }

            $deltaBaseCrlNumber = Der::decodeUnsignedInt($baseDer['value']);
        }

        return ['crlNumber' => $crlNumber, 'deltaBaseCrlNumber' => $deltaBaseCrlNumber];
    }

    public function revokes(string $serialHex): bool
    {
        return \in_array($serialHex, $this->revokedSerials, true);
    }

    public function isDelta(): bool
    {
        return $this->deltaBaseCrlNumber !== null;
    }

    /**
     * @return array<string, string>
     */
    private static function parseExtensionsSequence(string $value): array
    {
        $extensions = [];

        foreach (Der::children($value) as $extension) {
            if ($extension['tag'] !== 0x30) {
                continue;
            }

            $parts = Der::children($extension['value']);

            if (\count($parts) < 2 || $parts[0]['tag'] !== 0x06) {
                continue;
            }

            $oidHex = Der::oidHex($parts[0]['value']);

            foreach (\array_slice($parts, 1) as $part) {
                if ($part['tag'] === 0x04) {
                    $extensions[$oidHex] = $part['value'];
                    break;
                }
            }
        }

        return $extensions;
    }
}
