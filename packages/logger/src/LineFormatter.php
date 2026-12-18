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
                . $record->channel . '.' . strtoupper($record->level) . ': ' . $record->message;
        }

        $format = $this->format;
        $replacements = [];

        if ($this->hasTimestamp) {
            $replacements['{timestamp}'] = $record->timestamp->format('Y-m-d H:i:s');
        }

        if ($this->hasLevel) {
            $replacements['{level}'] = strtoupper($record->level);
        }

        if ($this->hasChannel) {
            $replacements['{channel}'] = $record->channel;
        }

        if ($this->hasMessage) {
            $replacements['{message}'] = $record->message;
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
}
