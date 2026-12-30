<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\Mysql\Internal\PacketStream;
use Renesans\Database\Mysql\Internal\Protocol;
use Renesans\Database\Mysql\Internal\ProtocolException;

final class PacketStreamHardeningTest extends TestCase
{
    #[Test]
    public function rejectsMultipacketResponseExceedingMaximumSize(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'renesans-ps-');
        self::assertIsString($path);

        try {
            $handle = fopen($path, 'wb');
            self::assertIsResource($handle);
            $payload = str_repeat('A', Protocol::MAX_PACKET_LENGTH);
            $sequence = 0;

            for ($frame = 0; $frame < 4; $frame++) {
                fwrite($handle, "\xFF\xFF\xFF" . chr($sequence++ & 0xFF));
                fwrite($handle, $payload);
            }

            fwrite($handle, "\x05\x00\x00" . chr($sequence & 0xFF) . 'XXXXX');
            fclose($handle);

            $reader = fopen($path, 'rb');
            self::assertIsResource($reader);
            $reflection = new \ReflectionClass(PacketStream::class);
            $stream = $reflection->newInstanceWithoutConstructor();
            $property = $reflection->getProperty('stream');
            $property->setValue($stream, $reader);

            try {
                $stream->readPacket(null);
                self::fail('Expected oversized message rejection');
            } catch (ProtocolException $error) {
                self::assertStringContainsString('maximum allowed size', $error->getMessage());
            }

            self::assertTrue($stream->isClosed());
        } finally {
            @unlink($path);
        }
    }
}
