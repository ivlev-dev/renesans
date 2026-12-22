<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\QuicException;
use Renesans\Quic\Transport\TransportParameters;

final class TransportParametersTest extends TestCase
{
    #[Test]
    public function encodesAndDecodesAllSupportedParameters(): void
    {
        $parameters = new TransportParameters(
            originalDestinationConnectionId: new ConnectionId('orig-dcid'),
            maxIdleTimeout: 30000,
            statelessResetToken: \str_repeat("\xAB", 16),
            maxUdpPayloadSize: 1200,
            initialMaxData: 1_000_000,
            initialMaxStreamDataBidiLocal: 200_000,
            initialMaxStreamDataBidiRemote: 300_000,
            initialMaxStreamDataUni: 400_000,
            initialMaxStreamsBidi: 10,
            initialMaxStreamsUni: 20,
            ackDelayExponent: 5,
            maxAckDelay: 100,
            disableActiveMigration: true,
            activeConnectionIdLimit: 4,
            initialSourceConnectionId: new ConnectionId('local-scid'),
            retrySourceConnectionId: new ConnectionId('retry-scid'),
            maxDatagramFrameSize: 65_527,
        );

        $encoded = $parameters->encode();
        $decoded = TransportParameters::decode($encoded);

        self::assertSame('orig-dcid', $decoded->originalDestinationConnectionId?->bytes);
        self::assertSame(30000, $decoded->maxIdleTimeout);
        self::assertSame(\str_repeat("\xAB", 16), $decoded->statelessResetToken);
        self::assertSame(1200, $decoded->maxUdpPayloadSize);
        self::assertSame(1_000_000, $decoded->initialMaxData);
        self::assertSame(200_000, $decoded->initialMaxStreamDataBidiLocal);
        self::assertSame(300_000, $decoded->initialMaxStreamDataBidiRemote);
        self::assertSame(400_000, $decoded->initialMaxStreamDataUni);
        self::assertSame(10, $decoded->initialMaxStreamsBidi);
        self::assertSame(20, $decoded->initialMaxStreamsUni);
        self::assertSame(5, $decoded->ackDelayExponent);
        self::assertSame(100, $decoded->maxAckDelay);
        self::assertTrue($decoded->disableActiveMigration);
        self::assertSame(4, $decoded->activeConnectionIdLimit);
        self::assertSame('local-scid', $decoded->initialSourceConnectionId?->bytes);
        self::assertSame('retry-scid', $decoded->retrySourceConnectionId?->bytes);
        self::assertSame(65_527, $decoded->maxDatagramFrameSize);
    }

    #[Test]
    public function defaultsRoundTripAndUnknownParametersAreIgnored(): void
    {
        $cid = ConnectionId::fromHex('0102030405060708');
        $parameters = TransportParameters::defaults($cid);
        $decoded = TransportParameters::decode($parameters->encode());

        self::assertSame(1_048_576, $decoded->initialMaxData);
        self::assertSame(100, $decoded->initialMaxStreamsBidi);
        self::assertSame(65_527, $decoded->maxDatagramFrameSize);
        self::assertSame($cid->bytes, $decoded->initialSourceConnectionId?->bytes);

        $withUnknown = $parameters->encode() . "\x40\x7f\x03abc";
        self::assertSame($cid->bytes, TransportParameters::decode($withUnknown)->initialSourceConnectionId?->bytes);
    }

    #[Test]
    public function rejectsDuplicateTruncatedOrInvalidParameters(): void
    {
        $duplicate = "\x01\x01\x05\x01\x01\x06";
        $truncated = "\x01\x04abc";
        $badEmpty = "\x0c\x01x";
        $badToken = "\x02\x02ab";

        foreach ([$duplicate, $truncated, $badEmpty, $badToken] as $invalid) {
            try {
                TransportParameters::decode($invalid);
                self::fail('Invalid transport parameters must fail: ' . \bin2hex($invalid));
            } catch (QuicException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            new TransportParameters(maxAckDelay: 0x4000);
            self::fail('max_ack_delay out of range must fail');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(\InvalidArgumentException::class);
        new TransportParameters(statelessResetToken: 'short');
    }
}
