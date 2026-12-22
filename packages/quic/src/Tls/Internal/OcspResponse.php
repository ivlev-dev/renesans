<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

use Renesans\Quic\QuicException;

final readonly class OcspResponse
{
    public function __construct(
        public string $tbsRaw,
        public string $signatureAlgorithmOidHex,
        public string $signature,
        public string $serialHex,
        public int $certStatus,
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

        $basicDer = $responseBytes[1]['value'];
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

        $tbs = $basicParts[0];
        $tbsParts = Der::children($tbs['value']);
        $responseIndex = null;

        foreach ($tbsParts as $idx => $part) {
            if ($part['tag'] === 0x30) {
                $possibleResponses = Der::children($part['value']);

                if ($possibleResponses !== [] && $possibleResponses[0]['tag'] === 0x30) {
                    $candidate = Der::children($possibleResponses[0]['value']);

                    if (isset($candidate[0]) && $candidate[0]['tag'] === 0x30) {
                        $responseIndex = $idx;
                        break;
                    }
                }
            }
        }

        if ($responseIndex === null) {
            throw new QuicException('OCSP SingleResponse is missing');
        }

        $singleResponses = Der::children($tbsParts[$responseIndex]['value']);

        if ($singleResponses === [] || $singleResponses[0]['tag'] !== 0x30) {
            throw new QuicException('OCSP SingleResponse is invalid');
        }

        $singleParts = Der::children($singleResponses[0]['value']);

        if (\count($singleParts) < 3 || $singleParts[0]['tag'] !== 0x30) {
            throw new QuicException('OCSP SingleResponse structure is invalid');
        }

        $certIdParts = Der::children($singleParts[0]['value']);

        if (\count($certIdParts) < 4 || $certIdParts[3]['tag'] !== 0x02) {
            throw new QuicException('OCSP CertID is invalid');
        }

        $statusTag = $singleParts[1]['tag'];

        if (!\in_array($statusTag, [0x80, 0x81, 0x82], true)) {
            throw new QuicException('OCSP certStatus is invalid');
        }

        return new self(
            $tbs['raw'],
            Der::oidHex($algorithmParts[0]['value']),
            \substr($signatureBitString, 1),
            Der::normalizeSerialHex($certIdParts[3]['value']),
            $statusTag === 0x80 ? 0 : ($statusTag === 0x81 ? 1 : 2),
        );
    }
}
