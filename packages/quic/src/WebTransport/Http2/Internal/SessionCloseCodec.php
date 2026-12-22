<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2\Internal;

use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\WebTransport\Http2\WebTransportHttp2ProtocolException;
use Renesans\Quic\WebTransport\Http2\WebTransportHttp2Settings;

/**
 * WT_CLOSE_SESSION payload codec and application error code validation.
 *
 * @internal
 */
final class SessionCloseCodec
{
    public const int MAX_REASON_BYTES = 1024;

    public function assertApplicationErrorCode(int $errorCode): void
    {
        if ($errorCode < 0 || $errorCode > WebTransportHttp2Settings::MAX_ERROR_CODE) {
            throw new Http3Exception('WebTransport error code must be an unsigned 32-bit integer');
        }
    }

    public function truncateReason(string $value): string
    {
        if (\strlen($value) <= self::MAX_REASON_BYTES) {
            return \preg_match('//u', $value) === 1 ? $value : '';
        }

        $cut = \substr($value, 0, self::MAX_REASON_BYTES);

        while ($cut !== '' && \preg_match('//u', $cut) !== 1) {
            $cut = \substr($cut, 0, -1);
        }

        return $cut;
    }

    public function encodePayload(int $errorCode, string $reason): string
    {
        return \pack('N', $errorCode) . $reason;
    }

    /**
     * @return array{0: int, 1: string}
     */
    public function parse(string $value): array
    {
        if (\strlen($value) < 4) {
            throw $this->protocolError('Malformed WT_CLOSE_SESSION payload');
        }

        $unpacked = \unpack('Ncode', \substr($value, 0, 4));

        if ($unpacked === false) {
            throw $this->protocolError('Malformed WT_CLOSE_SESSION payload');
        }

        $reason = \substr($value, 4);

        if (\strlen($reason) > self::MAX_REASON_BYTES) {
            throw $this->protocolError('WT_CLOSE_SESSION reason exceeds 1024 bytes');
        }

        if ($reason !== '' && \preg_match('//u', $reason) !== 1) {
            throw $this->protocolError('WT_CLOSE_SESSION reason is not valid UTF-8');
        }

        return [(int) $unpacked['code'], $reason];
    }

    private function protocolError(string $message): WebTransportHttp2ProtocolException
    {
        return new WebTransportHttp2ProtocolException(WebTransportHttp2Settings::WT_ERROR, $message);
    }
}
