<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

use Closure;
use Renesans\Quic\ConnectionId;

/**
 * Issues, parses and validates stateless QUIC Retry tokens.
 *
 * @internal
 */
final class ConnectionRetryTokens
{
    private bool $requireRetry;

    private bool $retryValidated = false;

    private string $secret;

    private bool $secretInitialized;

    private ?string $issuedToken = null;

    private ?ConnectionId $issuedOriginalDestinationId = null;

    public function __construct(
        bool $requireRetry = false,
        ?string $secret = null,
        private readonly string $peerAddress = '',
        private readonly int $tokenTtl = 60,
        private readonly ?Closure $clock = null,
    ) {
        $this->requireRetry = $requireRetry;
        $this->secretInitialized = $secret !== null;
        $this->secret = $secret ?? '';
    }

    public function requiresValidation(): bool
    {
        return $this->requireRetry && !$this->retryValidated;
    }

    public function isRetryValidated(): bool
    {
        return $this->retryValidated;
    }

    public function hasIssuedToken(): bool
    {
        return $this->issuedToken !== null;
    }

    public function issueToken(ConnectionId $originalDestination): string
    {
        $token = $this->createToken($originalDestination);
        $this->issuedToken = $token;
        $this->issuedOriginalDestinationId = $originalDestination;

        return $token;
    }

    public function validateIncomingToken(
        string $token,
        ConnectionId $destination,
        ConnectionId $localConnectionId,
    ): ?ConnectionId {
        $parsed = $this->parseToken($token);

        if ($parsed === null || !$this->isFresh($parsed['timestamp'])) {
            return null;
        }

        if ($this->issuedOriginalDestinationId !== null
            && !$parsed['originalDestination']->equals($this->issuedOriginalDestinationId)) {
            return null;
        }

        if (!$destination->equals($localConnectionId)) {
            return null;
        }

        $this->retryValidated = true;

        return $this->issuedOriginalDestinationId ?? $parsed['originalDestination'];
    }

    private function createToken(ConnectionId $originalDestination): string
    {
        $payload = "\x01"
            . \pack('N', $this->currentTimestamp())
            . \pack('C', $originalDestination->length())
            . $originalDestination->bytes;
        $mac = \hash_hmac(
            'sha256',
            $payload . "\x00" . $this->peerAddress,
            $this->retrySecret(),
            true,
        );

        return $payload . $mac;
    }

    /**
     * @return array{timestamp: int, originalDestination: ConnectionId}|null
     */
    private function parseToken(string $token): ?array
    {
        if (\strlen($token) < 1 + 4 + 1 + 32 || $token[0] !== "\x01") {
            return null;
        }

        /** @var array{1: int}|false $unpacked */
        $unpacked = \unpack('N', \substr($token, 1, 4));

        if ($unpacked === false) {
            return null;
        }

        $timestamp = $unpacked[1];
        $destinationLength = \ord($token[5]);

        if ($destinationLength < 1 || $destinationLength > ConnectionId::MAX_LENGTH) {
            return null;
        }

        $payloadLength = 1 + 4 + 1 + $destinationLength;

        if (\strlen($token) !== $payloadLength + 32) {
            return null;
        }

        $payload = \substr($token, 0, $payloadLength);
        $mac = \substr($token, $payloadLength);
        $expectedMac = \hash_hmac(
            'sha256',
            $payload . "\x00" . $this->peerAddress,
            $this->retrySecret(),
            true,
        );

        if (!\hash_equals($expectedMac, $mac)) {
            return null;
        }

        return [
            'timestamp' => $timestamp,
            'originalDestination' => new ConnectionId(\substr($token, 6, $destinationLength)),
        ];
    }

    private function isFresh(int $timestamp): bool
    {
        $age = $this->currentTimestamp() - $timestamp;

        return $age >= -5 && $age <= $this->tokenTtl;
    }

    private function currentTimestamp(): int
    {
        return $this->clock !== null ? ($this->clock)() : \time();
    }

    private function retrySecret(): string
    {
        if (!$this->secretInitialized) {
            $this->secret = \random_bytes(32);
            $this->secretInitialized = true;
        }

        return $this->secret;
    }
}
