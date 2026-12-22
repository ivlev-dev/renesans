<?php

declare(strict_types=1);

namespace Renesans\Logger;

use Renesans\Logger\Internal\ValueNormalizer;

final class LineFormatter implements FormatterInterface
{
    public const DEFAULT_FORMAT = '[{timestamp}] {channel}.{level}: {message}';

    private readonly bool $hasTimestamp;

    private readonly bool $hasLevel;

    private readonly bool $hasChannel;

    private readonly bool $hasMessage;

    private readonly bool $hasContext;

    private readonly bool $isDefault;

    public function __construct(private readonly string $format = self::DEFAULT_FORMAT)
    {
        $this->isDefault = $format === self::DEFAULT_FORMAT;
        $this->hasTimestamp = str_contains($format, '{timestamp}');
        $this->hasLevel = str_contains($format, '{level}');
        $this->hasChannel = str_contains($format, '{channel}');
        $this->hasMessage = str_contains($format, '{message}');
        $this->hasContext = str_contains($format, '{context}');
    }

    public function format(LogRecord $record): string
    {
        if ($this->isDefault) {
            return '[' . $record->timestamp->format('Y-m-d H:i:s') . '] '
                . self::escapeControlCharacters($record->channel)
                . '.' . self::escapeControlCharacters(strtoupper($record->level))
                . ': ' . self::escapeControlCharacters($record->message);
        }

        $format = $this->format;
        $replacements = [];

        if ($this->hasTimestamp) {
            $replacements['{timestamp}'] = $record->timestamp->format('Y-m-d H:i:s');
        }

        if ($this->hasLevel) {
            $replacements['{level}'] = self::escapeControlCharacters(strtoupper($record->level));
        }

        if ($this->hasChannel) {
            $replacements['{channel}'] = self::escapeControlCharacters($record->channel);
        }

        if ($this->hasMessage) {
            $replacements['{message}'] = self::escapeControlCharacters($record->message);
        }

        if ($this->hasContext) {
            $replacements['{context}'] = $record->context === [] ? '' : ValueNormalizer::encode($record->context);
        }

        return $replacements === [] ? $format : strtr($format, $replacements);
    }

    public function getFormat(): string
    {
        return $this->format;
    }

    /**
     * Escapes CR/LF and other ASCII control characters so user-controlled values
     * cannot forge additional log lines or terminal control sequences.
     */
    private static function escapeControlCharacters(string $value): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) !== 1) {
            return $value;
        }

        return (string) preg_replace_callback(
            '/[\x00-\x1F\x7F]/',
            static function (array $matches): string {
                return match ($matches[0]) {
                    "\r" => '\\r',
                    "\n" => '\\n',
                    "\t" => '\\t',
                    default => sprintf('\\x%02X', ord($matches[0])),
                };
            },
            $value,
        );
    }
}
