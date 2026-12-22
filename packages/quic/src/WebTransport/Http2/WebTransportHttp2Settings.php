<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use InvalidArgumentException;
use Renesans\Http2\Connection\SettingsState;

/**
 * HTTP/2 SETTINGS identifiers and error codes used by WebTransport over
 * HTTP/2 (draft-ietf-webtrans-http2-16).
 */
final class WebTransportHttp2Settings
{
    public const int ENABLE_CONNECT_PROTOCOL = 0x08;
    public const int WT_ENABLED = 0x2B67;

    public const int WT_INITIAL_MAX_DATA = 0x2B61;
    public const int WT_INITIAL_MAX_STREAM_DATA_UNI = 0x2B62;
    public const int WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL = 0x2B63;
    public const int WT_INITIAL_MAX_STREAMS_UNI = 0x2B64;
    public const int WT_INITIAL_MAX_STREAMS_BIDI = 0x2B65;
    public const int WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE = 0x2B66;

    /**
     * Draft-16 leaves the WebTransport HTTP/2 error codes as 0xTBD. These
     * explicit values are used for RST_STREAM of a failing CONNECT stream.
     */
    public const int WT_ERROR = 0x100;
    public const int WT_STREAM_STATE_ERROR = 0x101;
    public const int WT_FLOW_CONTROL_ERROR = 0x102;

    public const int MAX_STREAM_COUNT = 1 << 60;
    public const int MAX_VARINT = (1 << 62) - 1;

    public const int MAX_ERROR_CODE = 0xFFFF_FFFF;

    /** @return list<int> */
    public static function standardSettingIds(): array
    {
        return [
            1, // SETTINGS_HEADER_TABLE_SIZE
            2, // SETTINGS_ENABLE_PUSH
            3, // SETTINGS_MAX_CONCURRENT_STREAMS
            4, // SETTINGS_INITIAL_WINDOW_SIZE
            5, // SETTINGS_MAX_FRAME_SIZE
            6, // SETTINGS_MAX_HEADER_LIST_SIZE
        ];
    }

    public static function isStandardSetting(int $id): bool
    {
        return SettingsState::isStandardSetting($id);
    }

    public static function validateValue(int $id, int $value): void
    {
        if ($value < 0 || $value > self::MAX_ERROR_CODE) {
            throw new InvalidArgumentException('SETTINGS value must be an unsigned 32-bit integer');
        }

        if ($id === self::ENABLE_CONNECT_PROTOCOL && $value > 1) {
            throw new InvalidArgumentException('SETTINGS_ENABLE_CONNECT_PROTOCOL must be 0 or 1');
        }

        if ($id === self::WT_ENABLED && $value > 1) {
            throw new InvalidArgumentException('SETTINGS_WT_ENABLED must be 0 or 1');
        }
    }

    /**
     * Maps a WebTransport-Init header dictionary or SETTINGS array (as seen
     * from the endpoint that advertised it) to that endpoint's incoming
     * stream data limits.
     *
     * @param array<int, int> $settings
     * @param array<string, int> $init
     * @return array{uni: int, localBidi: int, remoteBidi: int}
     */
    public static function incomingStreamDataLimits(array $settings, array $init): array
    {
        return [
            'uni' => \max($settings[self::WT_INITIAL_MAX_STREAM_DATA_UNI] ?? 0, $init['u'] ?? 0),
            'localBidi' => \max(
                $settings[self::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL] ?? 0,
                $init['bl'] ?? 0,
            ),
            'remoteBidi' => \max(
                $settings[self::WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE] ?? 0,
                $init['br'] ?? 0,
            ),
        ];
    }

    /**
     * Initial WebTransport limits advertised by default through HTTP/2
     * SETTINGS. They match the Http2WebTransportSession defaults.
     *
     * @return array<int, int>
     */
    public static function defaultInitialLimits(): array
    {
        return [
            self::WT_INITIAL_MAX_DATA => 1_048_576,
            self::WT_INITIAL_MAX_STREAM_DATA_UNI => 1_048_576,
            self::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL => 1_048_576,
            self::WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE => 1_048_576,
            self::WT_INITIAL_MAX_STREAMS_UNI => 100,
            self::WT_INITIAL_MAX_STREAMS_BIDI => 100,
        ];
    }

    /**
     * @param array<int, int> $overrides
     * @return array<int, int>
     */
    public static function webTransportServerExtras(array $overrides = []): array
    {
        return \array_replace(
            self::defaultInitialLimits(),
            [
                self::ENABLE_CONNECT_PROTOCOL => 1,
                self::WT_ENABLED => 1,
            ],
            $overrides,
        );
    }

    /**
     * @param array<int, int> $overrides
     * @return array<int, int>
     */
    public static function webTransportClientExtras(array $overrides = []): array
    {
        return \array_replace(
            self::defaultInitialLimits(),
            [
                self::ENABLE_CONNECT_PROTOCOL => 1,
                self::WT_ENABLED => 1,
            ],
            $overrides,
        );
    }
}
