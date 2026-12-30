<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

use InvalidArgumentException;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameType;
use Renesans\Http2\Settings;

/**
 * Tracks local and peer HTTP/2 SETTINGS, including raw extension entries and
 * ACK-ordered local snapshots.
 */
final class SettingsState
{
    private const int MIN_MAX_FRAME_SIZE = 16384;
    private const int MAX_UINT32 = 0xFFFFFFFF;
    private const int MAX_WINDOW_SIZE = 0x7FFFFFFF;

    private Settings $localSettings;

    private Settings $peerSettings;

    /** @var array<int, int> */
    private array $localExtraSettings = [];

    /** @var array<int, int> */
    private array $peerExtraSettings = [];

    /** @var array<int, int> */
    private array $ackedLocalExtraSettings = [];

    private ?Settings $ackedLocalSettings = null;

    /** @var list<LocalSettingsSnapshot> */
    private array $pendingLocalSnapshots = [];

    /** @var (\Closure(int, int): void)|null */
    private readonly ?\Closure $extensionValidator;

    /**
     * @param array<int, int> $extraSettings Raw extension SETTINGS entries.
     * @param (callable(int, int): void)|null $extensionValidator throws InvalidArgumentException on invalid values.
     */
    public function __construct(
        Settings $localSettings = new Settings(),
        array $extraSettings = [],
        ?callable $extensionValidator = null,
        ?Settings $initialPeerSettings = null,
    ) {
        $this->localSettings = $localSettings;
        $this->peerSettings = $initialPeerSettings ?? new Settings();
        $this->extensionValidator = $extensionValidator === null ? null : \Closure::fromCallable($extensionValidator);

        $standardOverrides = [];

        foreach ($extraSettings as $id => $value) {
            $this->validateLocalEntry($id, $value);

            if (self::isStandardSetting($id)) {
                $standardOverrides[$id] = $value;
            } else {
                $this->localExtraSettings[$id] = $value;
            }
        }

        if ($standardOverrides !== []) {
            $this->localSettings = self::withStandardSettingOverrides($this->localSettings, $standardOverrides);
        }

        $this->ackedLocalSettings = $this->localSettings;
        $this->pendingLocalSnapshots[] = new LocalSettingsSnapshot($this->localSettings, $this->localExtraSettings);
    }

    public static function isStandardSetting(int $id): bool
    {
        return $id >= Settings::HEADER_TABLE_SIZE && $id <= Settings::MAX_HEADER_LIST_SIZE;
    }

    /**
     * Resolves a base Settings object plus raw extension/override entries into
     * the effective local Settings without keeping any connection state.
     *
     * @param array<int, int> $extraSettings
     * @param (callable(int, int): void)|null $extensionValidator
     */
    public static function effectiveLocalSettings(
        Settings $localSettings,
        array $extraSettings = [],
        ?callable $extensionValidator = null,
    ): Settings {
        return (new self($localSettings, $extraSettings, $extensionValidator))->local();
    }

    public function local(): Settings
    {
        return $this->localSettings;
    }

    public function peer(): Settings
    {
        return $this->peerSettings;
    }

    /** @return array<int, int> */
    public function localExtraSettings(): array
    {
        return $this->localExtraSettings;
    }

    /** @return array<int, int> */
    public function peerExtraSettings(): array
    {
        return $this->peerExtraSettings;
    }

    /** @return array<int, int> */
    public function ackedLocalExtraSettings(): array
    {
        return $this->ackedLocalExtraSettings;
    }

    public function ackedLocalSettings(): Settings
    {
        return $this->ackedLocalSettings ?? $this->localSettings;
    }

    public function localSetting(int $id): int
    {
        if (self::isStandardSetting($id)) {
            return self::standardSettingValue($this->localSettings, $id);
        }

        return $this->localExtraSettings[$id] ?? 0;
    }

    public function peerSetting(int $id): int
    {
        if (self::isStandardSetting($id)) {
            return self::standardSettingValue($this->peerSettings, $id);
        }

        return $this->peerExtraSettings[$id] ?? 0;
    }

    public function ackedLocalSetting(int $id): int
    {
        if (self::isStandardSetting($id)) {
            return self::standardSettingValue($this->ackedLocalSettings(), $id);
        }

        return $this->ackedLocalExtraSettings[$id] ?? 0;
    }

    /**
     * @return array<int, int>
     */
    public function localEntries(): array
    {
        return [
            Settings::HEADER_TABLE_SIZE => $this->localSettings->headerTableSize,
            Settings::ENABLE_PUSH => $this->localSettings->enablePush ? 1 : 0,
            Settings::MAX_CONCURRENT_STREAMS => $this->localSettings->maxConcurrentStreams,
            Settings::INITIAL_WINDOW_SIZE => $this->localSettings->initialWindowSize,
            Settings::MAX_FRAME_SIZE => $this->localSettings->maxFrameSize,
            Settings::MAX_HEADER_LIST_SIZE => $this->localSettings->maxHeaderListSize,
        ] + $this->localExtraSettings;
    }

    public function initialLocalFrame(): Frame
    {
        return self::encodeFrame($this->localEntries());
    }

    /**
     * Applies a local partial SETTINGS update, queues an ACK snapshot and
     * returns the frame carrying only the supplied entries.
     *
     * @param array<int, int> $entries
     */
    public function updateLocal(array $entries): Frame
    {
        if ($entries === []) {
            throw new InvalidArgumentException('SETTINGS update must contain at least one entry');
        }

        foreach ($entries as $id => $value) {
            $this->validateLocalEntry($id, $value);
        }

        $standardOverrides = [];

        foreach ($entries as $id => $value) {
            if (self::isStandardSetting($id)) {
                $standardOverrides[$id] = $value;
            } else {
                $this->localExtraSettings[$id] = $value;
            }
        }

        if ($standardOverrides !== []) {
            $this->localSettings = self::withStandardSettingOverrides($this->localSettings, $standardOverrides);
        }

        $this->pendingLocalSnapshots[] = new LocalSettingsSnapshot($this->localSettings, $this->localExtraSettings);

        return self::encodeFrame($entries);
    }

    public function applyPeerFrame(Frame $frame): SettingsUpdate
    {
        if (!$frame->is(FrameType::SETTINGS)) {
            throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Expected SETTINGS frame');
        }

        FrameValidator::requireStreamZero($frame->streamId, 'SETTINGS');

        if ($frame->hasFlag(Flags::ACK)) {
            if ($frame->payload !== '') {
                throw ConnectionError::connection(
                    ErrorCode::FRAME_SIZE_ERROR,
                    'SETTINGS ACK frame must have empty payload',
                );
            }

            $acked = $this->acknowledgeLocal();

            return new SettingsUpdate(
                acknowledged: true,
                previous: $this->peerSettings,
                next: $this->peerSettings,
                entries: [],
                initialWindowDelta: 0,
                ackedLocal: $acked,
            );
        }

        return $this->applyPeerPayload($frame->payload);
    }

    /**
     * Applies a SETTINGS payload without ACK handling (used by h2c upgrade
     * HTTP2-Settings parameter and raw SETTINGS frames).
     */
    public function applyPeerPayload(string $payload): SettingsUpdate
    {
        if (\strlen($payload) % 6 !== 0) {
            throw ConnectionError::connection(
                ErrorCode::FRAME_SIZE_ERROR,
                'SETTINGS payload length must be a multiple of 6',
            );
        }

        $entries = $this->parseAndValidatePeerEntries($payload);
        $previous = $this->peerSettings;
        $nextExtraSettings = $this->peerExtraSettings;

        foreach ($entries as $id => $value) {
            if (!self::isStandardSetting($id)) {
                $nextExtraSettings[$id] = $value;
            }
        }

        $next = new Settings(
            headerTableSize: \array_key_exists(Settings::HEADER_TABLE_SIZE, $entries)
                ? $entries[Settings::HEADER_TABLE_SIZE]
                : $previous->headerTableSize,
            enablePush: \array_key_exists(Settings::ENABLE_PUSH, $entries)
                ? $entries[Settings::ENABLE_PUSH] === 1
                : $previous->enablePush,
            maxConcurrentStreams: \array_key_exists(Settings::MAX_CONCURRENT_STREAMS, $entries)
                ? $entries[Settings::MAX_CONCURRENT_STREAMS]
                : $previous->maxConcurrentStreams,
            initialWindowSize: \array_key_exists(Settings::INITIAL_WINDOW_SIZE, $entries)
                ? $entries[Settings::INITIAL_WINDOW_SIZE]
                : $previous->initialWindowSize,
            maxFrameSize: \array_key_exists(Settings::MAX_FRAME_SIZE, $entries)
                ? $entries[Settings::MAX_FRAME_SIZE]
                : $previous->maxFrameSize,
            maxHeaderListSize: \array_key_exists(Settings::MAX_HEADER_LIST_SIZE, $entries)
                ? $entries[Settings::MAX_HEADER_LIST_SIZE]
                : $previous->maxHeaderListSize,
        );

        $this->peerSettings = $next;
        $this->peerExtraSettings = $nextExtraSettings;

        return new SettingsUpdate(
            acknowledged: false,
            previous: $previous,
            next: $next,
            entries: $entries,
            initialWindowDelta: $next->initialWindowSize - $previous->initialWindowSize,
        );
    }

    public function acknowledgeLocal(): ?LocalSettingsSnapshot
    {
        if ($this->pendingLocalSnapshots === []) {
            return null;
        }

        $snapshot = \array_shift($this->pendingLocalSnapshots);
        $this->ackedLocalSettings = $snapshot->settings;
        $this->ackedLocalExtraSettings = $snapshot->extraSettings;

        return $snapshot;
    }

    public function pendingLocalSnapshotCount(): int
    {
        return \count($this->pendingLocalSnapshots);
    }

    /**
     * @param array<int, int> $entries
     */
    public static function encodeFrame(array $entries): Frame
    {
        $payload = '';

        foreach ($entries as $id => $value) {
            $payload .= \pack('nN', $id, $value);
        }

        return Frame::settings($payload);
    }

    /**
     * @param array<int, int> $overrides
     */
    private static function withStandardSettingOverrides(Settings $settings, array $overrides): Settings
    {
        return new Settings(
            headerTableSize: $overrides[Settings::HEADER_TABLE_SIZE] ?? $settings->headerTableSize,
            enablePush: \array_key_exists(Settings::ENABLE_PUSH, $overrides)
                ? $overrides[Settings::ENABLE_PUSH] === 1
                : $settings->enablePush,
            maxConcurrentStreams: $overrides[Settings::MAX_CONCURRENT_STREAMS] ?? $settings->maxConcurrentStreams,
            initialWindowSize: $overrides[Settings::INITIAL_WINDOW_SIZE] ?? $settings->initialWindowSize,
            maxFrameSize: $overrides[Settings::MAX_FRAME_SIZE] ?? $settings->maxFrameSize,
            maxHeaderListSize: $overrides[Settings::MAX_HEADER_LIST_SIZE] ?? $settings->maxHeaderListSize,
        );
    }

    private static function standardSettingValue(Settings $settings, int $id): int
    {
        return match ($id) {
            Settings::HEADER_TABLE_SIZE => $settings->headerTableSize,
            Settings::ENABLE_PUSH => $settings->enablePush ? 1 : 0,
            Settings::MAX_CONCURRENT_STREAMS => $settings->maxConcurrentStreams,
            Settings::INITIAL_WINDOW_SIZE => $settings->initialWindowSize,
            Settings::MAX_FRAME_SIZE => $settings->maxFrameSize,
            Settings::MAX_HEADER_LIST_SIZE => $settings->maxHeaderListSize,
            default => 0,
        };
    }

    private function validateLocalEntry(int $id, int $value): void
    {
        if ($id < 0 || $id > 0xFFFF) {
            throw new InvalidArgumentException('SETTINGS identifier must be in range 0..65535');
        }

        if ($value < 0 || $value > self::MAX_UINT32) {
            throw new InvalidArgumentException('SETTINGS value must be an unsigned 32-bit integer');
        }

        $this->validateEntryRules($id, $value, false);

        if (!self::isStandardSetting($id) && $this->extensionValidator !== null) {
            ($this->extensionValidator)($id, $value);
        }
    }

    private function validateEntryRules(int $id, int $value, bool $peer): void
    {
        switch ($id) {
            case Settings::ENABLE_PUSH:
                if ($value > 1) {
                    $message = 'ENABLE_PUSH must be 0 or 1';
                    throw $peer
                        ? ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, $message)
                        : new InvalidArgumentException($message);
                }
                break;
            case Settings::INITIAL_WINDOW_SIZE:
                if ($value > self::MAX_WINDOW_SIZE) {
                    $message = 'INITIAL_WINDOW_SIZE exceeds 2147483647';
                    throw $peer
                        ? ConnectionError::connection(ErrorCode::FLOW_CONTROL_ERROR, $message)
                        : new InvalidArgumentException($message);
                }
                break;
            case Settings::MAX_FRAME_SIZE:
                if ($value < self::MIN_MAX_FRAME_SIZE || $value > FrameCodec::MAX_FRAME_SIZE) {
                    $message = 'MAX_FRAME_SIZE must be in range 16384..16777215';
                    throw $peer
                        ? ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, $message)
                        : new InvalidArgumentException($message);
                }
                break;
        }
    }

    /**
     * @return array<int, int>
     */
    private function parseAndValidatePeerEntries(string $payload): array
    {
        $entries = [];
        $length = \strlen($payload);

        for ($offset = 0; $offset < $length; $offset += 6) {
            $entry = \unpack('nid/Nvalue', $payload, $offset);

            if ($entry === false) {
                throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Unable to decode SETTINGS entry');
            }

            $id = (int) $entry['id'];
            $value = (int) $entry['value'];
            $this->validateEntryRules($id, $value, true);

            if (!self::isStandardSetting($id) && $this->extensionValidator !== null) {
                try {
                    ($this->extensionValidator)($id, $value);
                } catch (InvalidArgumentException $error) {
                    throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, $error->getMessage(), $error);
                }
            }

            $entries[$id] = $value;
        }

        return $entries;
    }
}
