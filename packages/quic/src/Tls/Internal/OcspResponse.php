<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

use Renesans\Quic\QuicException;

final readonly class OcspResponse
{
    /**
     * @param list<string> $certificatesDer
     */
    public function __construct(
        public string $tbsRaw,
        public string $signatureAlgorithmOidHex,
        public string $signature,
        public string $serialHex,
        public int $certStatus,
        public string $hashAlgorithmOidHex = '',
        public string $issuerNameHash = '',
        public string $issuerKeyHash = '',
        public ?string $responderNameType = null,
        public ?string $responderNameDer = null,
        public ?string $responderKeyHash = null,
        public ?int $producedAt = null,
        public ?int $thisUpdate = null,
        public ?int $nextUpdate = null,
        public array $certificatesDer = [],
        public ?int $revokedAt = null,
    ) {
    }

    public static function fromDer(string $der): self
    {
        $offset = 0;
        $root = Der::read($der, $offset);

        if ($root['tag'] !== 0x30 || $offset !== \strlen($der)) {
            throw new QuicException('Invalid OCSP response');
        }

        $parts = Der::children($root['value']);
        $basic = self::parseBasicResponse(self::extractBasicDer($parts));
        $tbs = $basic['tbs'];
        $algorithmParts = $basic['algorithmParts'];
        $tbsParts = Der::children($tbs['value']);
        $position = 0;

        if (isset($tbsParts[$position]) && $tbsParts[$position]['tag'] === 0xA0) {
            $position++;
        }

        $responder = self::parseResponder($tbsParts, $position);
        $producedAt = self::parseProducedAt($tbsParts, $position);
        $singleParts = self::parseFirstSingleResponse($tbsParts, $position);
        $certId = self::parseCertId($singleParts);
        $status = self::parseCertStatus($singleParts);
        $thisUpdate = self::parseThisUpdate($singleParts);
        $nextUpdate = self::parseNextUpdate($singleParts);

        return new self(
            $tbs['raw'],
            Der::oidHex($algorithmParts[0]['value']),
            \substr($basic['signature'], 1),
            Der::normalizeSerialHex($certId['serialRaw']),
            $status['status'],
            Der::oidHex($certId['hashAlgorithmDer']),
            $certId['issuerNameHash'],
            $certId['issuerKeyHash'],
            $responder['type'],
            $responder['nameDer'],
            $responder['keyHash'],
            $producedAt,
            $thisUpdate,
            $nextUpdate,
            $basic['certificates'],
            $status['revokedAt'],
        );
    }

    /**
     * @param list<array{tag: int, value: string, raw: string, next: int}> $parts
     */
    private static function extractBasicDer(array $parts): string
    {
        if (\count($parts) < 2 || $parts[0]['tag'] !== 0x0A || $parts[0]['value'] !== "\x00") {
            throw new QuicException('OCSP response is not successful');
        }

        if ($parts[1]['tag'] !== 0xA0) {
            throw new QuicException('OCSP responseBytes are missing');
        }

        $responseBytesWrapper = Der::children($parts[1]['value']);

        if (\count($responseBytesWrapper) !== 1 || $responseBytesWrapper[0]['tag'] !== 0x30) {
            throw new QuicException('Invalid OCSP responseBytes');
        }

        $responseBytes = Der::children($responseBytesWrapper[0]['value']);

        if (\count($responseBytes) !== 2 || $responseBytes[0]['tag'] !== 0x06 || $responseBytes[1]['tag'] !== 0x04) {
            throw new QuicException('Invalid OCSP responseBytes fields');
        }

        if (Der::oidHex($responseBytes[0]['value']) !== '2b0601050507300101') {
            throw new QuicException('Unsupported OCSP response type');
        }

        return $responseBytes[1]['value'];
    }

    /**
     * @return array{
     *     tbs: array{tag: int, value: string, raw: string, next: int},
     *     algorithmParts: list<array{tag: int, value: string, raw: string, next: int}>,
     *     signature: string,
     *     certificates: list<string>
     * }
     */
    private static function parseBasicResponse(string $basicDer): array
    {
        $basicOffset = 0;
        $basicRoot = Der::read($basicDer, $basicOffset);

        if ($basicRoot['tag'] !== 0x30 || $basicOffset !== \strlen($basicDer)) {
            throw new QuicException('Invalid OCSP BasicResponse');
        }

        $basicParts = Der::children($basicRoot['value']);

        if (\count($basicParts) < 3 || $basicParts[0]['tag'] !== 0x30 || $basicParts[1]['tag'] !== 0x30 || $basicParts[2]['tag'] !== 0x03) {
            throw new QuicException('Invalid OCSP BasicResponse fields');
        }

        $algorithmParts = Der::children($basicParts[1]['value']);

        if ($algorithmParts === [] || $algorithmParts[0]['tag'] !== 0x06) {
            throw new QuicException('Invalid OCSP signature algorithm');
        }

        $signatureBitString = $basicParts[2]['value'];

        if ($signatureBitString === '' || \ord($signatureBitString[0]) !== 0) {
            throw new QuicException('Invalid OCSP signature');
        }

        $certificatesDer = [];

        if (isset($basicParts[3]) && $basicParts[3]['tag'] === 0xA0) {
            $certificatesDer = self::parseCertificates($basicParts[3]['value']);
        }

        return [
            'tbs' => $basicParts[0],
            'algorithmParts' => $algorithmParts,
            'signature' => $signatureBitString,
            'certificates' => $certificatesDer,
        ];
    }

    /**
     * @param list<array{tag: int, value: string, raw: string, next: int}> $tbsParts
     * @return array{type: string, nameDer: ?string, keyHash: ?string}
     */
    private static function parseResponder(array $tbsParts, int &$position): array
    {
        if (!isset($tbsParts[$position]) || !\in_array($tbsParts[$position]['tag'], [0xA1, 0xA2], true)) {
            throw new QuicException('OCSP responderID is invalid');
        }

        $responderPart = $tbsParts[$position++];
        $responderNameType = $responderPart['tag'] === 0xA1 ? 'byName' : 'byKey';
        $responderNameDer = null;
        $responderKeyHash = null;

        if ($responderNameType === 'byName') {
            $nameChildren = Der::children($responderPart['value']);

            if (\count($nameChildren) !== 1 || $nameChildren[0]['tag'] !== 0x30) {
                throw new QuicException('OCSP byName responderID is invalid');
            }

            $responderNameDer = $nameChildren[0]['raw'];
        } else {
            $keyChildren = Der::children($responderPart['value']);

            if (\count($keyChildren) === 1 && $keyChildren[0]['tag'] === 0x04) {
                $responderKeyHash = $keyChildren[0]['value'];
            } elseif (\strlen($responderPart['value']) === 20) {
                $responderKeyHash = $responderPart['value'];
            } else {
                throw new QuicException('OCSP byKey responderID is invalid');
            }
        }

        return [
            'type' => $responderNameType,
            'nameDer' => $responderNameDer,
            'keyHash' => $responderKeyHash,
        ];
    }

    /**
     * @param list<array{tag: int, value: string, raw: string, next: int}> $tbsParts
     */
    private static function parseProducedAt(array $tbsParts, int &$position): int
    {
        if (!isset($tbsParts[$position]) || !\in_array($tbsParts[$position]['tag'], [0x17, 0x18], true)) {
            throw new QuicException('OCSP producedAt is invalid');
        }

        $producedAt = Der::parseTime($tbsParts[$position]['tag'], $tbsParts[$position]['value']);
        $position++;

        return $producedAt;
    }

    /**
     * @param list<array{tag: int, value: string, raw: string, next: int}> $tbsParts
     * @return list<array{tag: int, value: string, raw: string, next: int}>
     */
    private static function parseFirstSingleResponse(array $tbsParts, int $position): array
    {
        if (!isset($tbsParts[$position]) || $tbsParts[$position]['tag'] !== 0x30) {
            throw new QuicException('OCSP SingleResponse is missing');
        }

        $singleResponses = Der::children($tbsParts[$position]['value']);

        if ($singleResponses === [] || $singleResponses[0]['tag'] !== 0x30) {
            throw new QuicException('OCSP SingleResponse is invalid');
        }

        $singleParts = Der::children($singleResponses[0]['value']);

        if (\count($singleParts) < 3 || $singleParts[0]['tag'] !== 0x30) {
            throw new QuicException('OCSP SingleResponse structure is invalid');
        }

        return $singleParts;
    }

    /**
     * @param list<array{tag: int, value: string, raw: string, next: int}> $singleParts
     * @return array{hashAlgorithmDer: string, issuerNameHash: string, issuerKeyHash: string, serialRaw: string}
     */
    private static function parseCertId(array $singleParts): array
    {
        $certIdParts = Der::children($singleParts[0]['value']);

        if (
            \count($certIdParts) < 4
            || $certIdParts[0]['tag'] !== 0x30
            || $certIdParts[1]['tag'] !== 0x04
            || $certIdParts[2]['tag'] !== 0x04
            || $certIdParts[3]['tag'] !== 0x02
        ) {
            throw new QuicException('OCSP CertID is invalid');
        }

        $certIdAlgorithmParts = Der::children($certIdParts[0]['value']);

        if ($certIdAlgorithmParts === [] || $certIdAlgorithmParts[0]['tag'] !== 0x06) {
            throw new QuicException('OCSP CertID hash algorithm is invalid');
        }

        return [
            'hashAlgorithmDer' => $certIdAlgorithmParts[0]['value'],
            'issuerNameHash' => $certIdParts[1]['value'],
            'issuerKeyHash' => $certIdParts[2]['value'],
            'serialRaw' => $certIdParts[3]['value'],
        ];
    }

    /**
     * @param list<array{tag: int, value: string, raw: string, next: int}> $singleParts
     * @return array{status: int, revokedAt: ?int}
     */
    private static function parseCertStatus(array $singleParts): array
    {
        $statusTag = $singleParts[1]['tag'];

        if (!\in_array($statusTag, [0x80, 0x81, 0xA1, 0x82, 0xA2], true)) {
            throw new QuicException('OCSP certStatus is invalid');
        }

        $certStatus = match ($statusTag) {
            0x80 => 0,
            0x81, 0xA1 => 1,
            default => 2,
        };

        $revokedAt = null;

        if ($certStatus === 1) {
            $revokedValue = $singleParts[1]['value'];

            if (\str_starts_with($revokedValue, "\x30")) {
                $revokedOffset = 0;
                $revokedSequence = Der::read($revokedValue, $revokedOffset);
                $revokedParts = Der::children($revokedSequence['value']);
            } else {
                $revokedParts = Der::children($revokedValue);
            }

            if ($revokedParts !== [] && \in_array($revokedParts[0]['tag'], [0x17, 0x18], true)) {
                $revokedAt = Der::parseTime($revokedParts[0]['tag'], $revokedParts[0]['value']);
            }
        }

        return ['status' => $certStatus, 'revokedAt' => $revokedAt];
    }

    /**
     * @param list<array{tag: int, value: string, raw: string, next: int}> $singleParts
     */
    private static function parseThisUpdate(array $singleParts): int
    {
        if (!\in_array($singleParts[2]['tag'], [0x17, 0x18], true)) {
            throw new QuicException('OCSP thisUpdate is invalid');
        }

        return Der::parseTime($singleParts[2]['tag'], $singleParts[2]['value']);
    }

    /**
     * @param list<array{tag: int, value: string, raw: string, next: int}> $singleParts
     */
    private static function parseNextUpdate(array $singleParts): ?int
    {
        for ($index = 3; $index < \count($singleParts); $index++) {
            if ($singleParts[$index]['tag'] !== 0xA0) {
                continue;
            }

            $nextUpdateChildren = Der::children($singleParts[$index]['value']);

            if (\count($nextUpdateChildren) !== 1 || !\in_array($nextUpdateChildren[0]['tag'], [0x17, 0x18], true)) {
                throw new QuicException('OCSP nextUpdate is invalid');
            }

            return Der::parseTime($nextUpdateChildren[0]['tag'], $nextUpdateChildren[0]['value']);
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function parseCertificates(string $value): array
    {
        $outer = Der::children($value);

        if ($outer === []) {
            return [];
        }

        if (\count($outer) === 1 && $outer[0]['tag'] === 0x30) {
            $inner = Der::children($outer[0]['value']);

            if ($inner !== []) {
                $allSequences = true;

                foreach ($inner as $node) {
                    if ($node['tag'] !== 0x30) {
                        $allSequences = false;
                        break;
                    }
                }

                if ($allSequences) {
                    $certificates = [];

                    foreach ($inner as $node) {
                        $certificates[] = $node['raw'];
                    }

                    return $certificates;
                }
            }

            return [$outer[0]['raw']];
        }

        $certificates = [];

        foreach ($outer as $node) {
            if ($node['tag'] === 0x30) {
                $certificates[] = $node['raw'];
            }
        }

        return $certificates;
    }
}
