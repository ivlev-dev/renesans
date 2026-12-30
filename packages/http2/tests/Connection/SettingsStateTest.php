<?php

declare(strict_types=1);

namespace Renesans\Http2\Tests\Connection;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\Connection\ConnectionError;
use Renesans\Http2\Connection\SettingsState;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Frame;
use Renesans\Http2\Settings;

final class SettingsStateTest extends TestCase
{
    #[Test]
    public function tracksPartialLocalUpdatesAndAcknowledgedSnapshotsInOrder(): void
    {
        $state = new SettingsState(
            new Settings(maxConcurrentStreams: 10),
            [
                Settings::MAX_CONCURRENT_STREAMS => 12,
                0x2B67 => 1,
                0x2B61 => 100,
            ],
        );

        self::assertSame(12, $state->local()->maxConcurrentStreams);
        self::assertSame(1, $state->localSetting(0x2B67));
        self::assertSame(100, $state->localSetting(0x2B61));
        self::assertSame(4096, $state->localSetting(Settings::HEADER_TABLE_SIZE));
        self::assertSame(1, $state->pendingLocalSnapshotCount());
        self::assertSame(0, $state->ackedLocalSetting(0x2B61));

        $initial = $state->initialLocalFrame();
        $initialEntries = $this->entries($initial);
        self::assertSame(12, $initialEntries[Settings::MAX_CONCURRENT_STREAMS]);
        self::assertSame(1, $initialEntries[0x2B67]);
        self::assertSame(100, $initialEntries[0x2B61]);

        $update = $state->updateLocal([0x2B61 => 200]);
        self::assertSame([0x2B61 => 200], $this->entries($update));
        self::assertSame(200, $state->localSetting(0x2B61));
        self::assertSame(0, $state->ackedLocalSetting(0x2B61));
        self::assertSame(2, $state->pendingLocalSnapshotCount());

        $ack = $state->applyPeerFrame(Frame::settings('', true));
        self::assertTrue($ack->acknowledged);
        self::assertSame(100, $state->ackedLocalSetting(0x2B61));
        self::assertSame(12, $state->ackedLocalSetting(Settings::MAX_CONCURRENT_STREAMS));

        $state->applyPeerFrame(Frame::settings('', true));
        self::assertSame(200, $state->ackedLocalSetting(0x2B61));
        self::assertSame(12, $state->ackedLocalSettings()->maxConcurrentStreams);
        self::assertSame(200, $state->ackedLocalExtraSettings()[0x2B61]);

        $state->updateLocal([Settings::HEADER_TABLE_SIZE => 2048]);
        self::assertSame(2048, $state->local()->headerTableSize);
        self::assertSame(1, $state->pendingLocalSnapshotCount());
    }

    #[Test]
    public function ackedStandardSettingsUseAcknowledgedSnapshot(): void
    {
        $state = new SettingsState(new Settings(
            headerTableSize: 4096,
            maxConcurrentStreams: 10,
            initialWindowSize: 65535,
            maxFrameSize: 16384,
        ));

        $state->updateLocal([
            Settings::HEADER_TABLE_SIZE => 2048,
            Settings::MAX_CONCURRENT_STREAMS => 20,
            Settings::INITIAL_WINDOW_SIZE => 131072,
            Settings::MAX_FRAME_SIZE => 32768,
        ]);

        self::assertSame(2048, $state->localSetting(Settings::HEADER_TABLE_SIZE));
        self::assertSame(20, $state->localSetting(Settings::MAX_CONCURRENT_STREAMS));
        self::assertSame(4096, $state->ackedLocalSetting(Settings::HEADER_TABLE_SIZE));
        self::assertSame(10, $state->ackedLocalSetting(Settings::MAX_CONCURRENT_STREAMS));
        self::assertSame(65535, $state->ackedLocalSetting(Settings::INITIAL_WINDOW_SIZE));
        self::assertSame(16384, $state->ackedLocalSetting(Settings::MAX_FRAME_SIZE));

        $state->applyPeerFrame(Frame::settings('', true));
        self::assertSame(4096, $state->ackedLocalSetting(Settings::HEADER_TABLE_SIZE));
        self::assertSame(10, $state->ackedLocalSetting(Settings::MAX_CONCURRENT_STREAMS));

        $state->applyPeerFrame(Frame::settings('', true));
        self::assertSame(2048, $state->ackedLocalSetting(Settings::HEADER_TABLE_SIZE));
        self::assertSame(20, $state->ackedLocalSetting(Settings::MAX_CONCURRENT_STREAMS));
        self::assertSame(131072, $state->ackedLocalSetting(Settings::INITIAL_WINDOW_SIZE));
        self::assertSame(32768, $state->ackedLocalSetting(Settings::MAX_FRAME_SIZE));
    }

    #[Test]
    public function appliesPeerSettingsPartiallyAndPreservesExtensionValues(): void
    {
        $state = new SettingsState(
            new Settings(),
            [],
            static function (int $id, int $value): void {
                if ($id === 0x2B67 && $value > 1) {
                    throw new InvalidArgumentException('SETTINGS_WT_ENABLED must be 0 or 1');
                }
            },
            new Settings(maxConcurrentStreams: 0xFFFFFFFF),
        );

        $update = $state->applyPeerFrame(Frame::settings(
            \pack('nN', Settings::MAX_CONCURRENT_STREAMS, 7)
            . \pack('nN', Settings::INITIAL_WINDOW_SIZE, 100000)
            . \pack('nN', 0x2B61, 500)
            . \pack('nN', 0x2B67, 1),
        ));

        self::assertFalse($update->acknowledged);
        self::assertSame(0xFFFFFFFF, $update->previous->maxConcurrentStreams);
        self::assertSame(7, $update->next->maxConcurrentStreams);
        self::assertSame(100000, $update->next->initialWindowSize);
        self::assertSame(100000 - 65535, $update->initialWindowDelta);
        self::assertSame(4096, $update->next->headerTableSize);
        self::assertSame(16384, $update->next->maxFrameSize);
        self::assertSame(500, $state->peerSetting(0x2B61));
        self::assertSame(1, $state->peerSetting(0x2B67));
        self::assertSame(0, $state->peerSetting(0x2B62));

        $second = $state->applyPeerFrame(Frame::settings(\pack('nN', 0x2B62, 777)));
        self::assertSame(100000, $second->next->initialWindowSize);
        self::assertSame(7, $second->next->maxConcurrentStreams);
        self::assertSame(777, $state->peerSetting(0x2B62));
        self::assertSame(500, $state->peerSetting(0x2B61));
        self::assertSame([0x2B61 => 500, 0x2B67 => 1, 0x2B62 => 777], $state->peerExtraSettings());

        $zero = $state->applyPeerFrame(Frame::settings(\pack('nN', Settings::MAX_CONCURRENT_STREAMS, 0)));
        self::assertTrue($zero->has(Settings::MAX_CONCURRENT_STREAMS));
        self::assertSame(0, $state->peer()->maxConcurrentStreams);
    }

    #[Test]
    public function rejectsInvalidPeerSettingsWithRfcErrorCodes(): void
    {
        $cases = [
            'enable_push' => [
                \pack('nN', Settings::ENABLE_PUSH, 2),
                ErrorCode::PROTOCOL_ERROR,
            ],
            'initial_window' => [
                \pack('nN', Settings::INITIAL_WINDOW_SIZE, 0x80000000),
                ErrorCode::FLOW_CONTROL_ERROR,
            ],
            'max_frame_size' => [
                \pack('nN', Settings::MAX_FRAME_SIZE, 16383),
                ErrorCode::PROTOCOL_ERROR,
            ],
            'payload_length' => [
                '12345',
                ErrorCode::FRAME_SIZE_ERROR,
            ],
            'extension_validator' => [
                \pack('nN', 0x2B67, 2),
                ErrorCode::PROTOCOL_ERROR,
            ],
        ];

        foreach ($cases as $name => [$payload, $expectedCode]) {
            $state = new SettingsState(
                new Settings(),
                [],
                static function (int $id, int $value): void {
                    if ($id === 0x2B67 && $value > 1) {
                        throw new InvalidArgumentException('SETTINGS_WT_ENABLED must be 0 or 1');
                    }
                },
            );

            try {
                $state->applyPeerFrame(Frame::settings($payload));
                self::fail('Expected ConnectionError for ' . $name);
            } catch (ConnectionError $error) {
                self::assertSame($expectedCode, $error->errorCode, $name);
            }
        }

        $state = new SettingsState();

        try {
            $state->applyPeerFrame(Frame::settings('x', true));
            self::fail('Expected ConnectionError for non-empty ACK');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::FRAME_SIZE_ERROR, $error->errorCode);
        }

        try {
            $state->applyPeerFrame(new Frame(4, 0, 1, ''));
            self::fail('Expected ConnectionError for non-zero SETTINGS stream');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::PROTOCOL_ERROR, $error->errorCode);
        }
    }

    #[Test]
    public function validatesLocalUpdatesAndInitialExtensionSettings(): void
    {
        $state = new SettingsState(
            new Settings(),
            [Settings::MAX_CONCURRENT_STREAMS => 5],
            static function (int $id, int $value): void {
                if ($id === 0x2B67 && $value > 1) {
                    throw new InvalidArgumentException('invalid extension value');
                }
            },
        );
        self::assertSame(5, $state->local()->maxConcurrentStreams);

        foreach ([
            static fn (): Frame => $state->updateLocal([]),
            static fn (): Frame => $state->updateLocal([-1 => 1]),
            static fn (): Frame => $state->updateLocal([0x2B61 => 0x1_0000_0000]),
            static fn (): Frame => $state->updateLocal([0x2B67 => 2]),
            static fn (): Frame => $state->updateLocal([Settings::MAX_FRAME_SIZE => 100]),
        ] as $operation) {
            try {
                $operation();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            new SettingsState(new Settings(), [0x2B67 => 2], static function (int $id, int $value): void {
                if ($id === 0x2B67 && $value > 1) {
                    throw new InvalidArgumentException('invalid extension value');
                }
            });
            self::fail('Expected InvalidArgumentException for invalid initial extension value');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $state->updateLocal([
            Settings::INITIAL_WINDOW_SIZE => 131072,
            Settings::ENABLE_PUSH => 0,
            0x2B61 => 999,
        ]);
        self::assertSame(131072, $state->local()->initialWindowSize);
        self::assertFalse($state->local()->enablePush);
        self::assertSame(999, $state->localSetting(0x2B61));
    }

    /**
     * @return array<int, int>
     */
    private function entries(Frame $frame): array
    {
        $entries = [];
        $length = \strlen($frame->payload);

        for ($offset = 0; $offset < $length; $offset += 6) {
            $entry = \unpack('nid/Nvalue', $frame->payload, $offset);
            self::assertIsArray($entry);
            $entries[(int) $entry['id']] = (int) $entry['value'];
        }

        return $entries;
    }
}
