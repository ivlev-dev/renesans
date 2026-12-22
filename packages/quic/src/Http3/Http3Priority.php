<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

/**
 * RFC 9218 Extensible Priorities structured field dictionary for HTTP/3.
 */
final readonly class Http3Priority
{
    public const int MIN_URGENCY = 0;

    public const int MAX_URGENCY = 7;

    public const int DEFAULT_URGENCY = 3;

    public function __construct(
        public int $urgency = self::DEFAULT_URGENCY,
        public bool $incremental = false,
    ) {
        if ($urgency < self::MIN_URGENCY || $urgency > self::MAX_URGENCY) {
            throw new Http3Exception('HTTP priority urgency must be between 0 and 7');
        }
    }

    public static function default(): self
    {
        return new self();
    }

    public static function parseHeader(?string $header): self
    {
        if ($header === null) {
            return self::default();
        }

        return self::parse($header);
    }

    public static function parse(string $header): self
    {
        $header = \trim($header);

        if ($header === '') {
            return self::default();
        }

        $urgency = self::DEFAULT_URGENCY;
        $incremental = false;

        foreach (self::splitDictionary($header) as $member) {
            $member = \trim($member);

            if ($member === '') {
                continue;
            }

            $equals = \strpos($member, '=');
            $keyPart = $equals === false ? $member : \substr($member, 0, $equals);
            $valuePart = $equals === false ? null : \substr($member, $equals + 1);
            $key = \strtolower(\trim($keyPart));

            if ($key === '') {
                throw new Http3Exception('Malformed HTTP priority header');
            }

            if ($valuePart !== null) {
                $semicolon = \strpos($valuePart, ';');

                if ($semicolon !== false) {
                    $valuePart = \substr($valuePart, 0, $semicolon);
                }

                $valuePart = \trim($valuePart);
            }

            if ($key === 'u') {
                if ($valuePart === null || \preg_match('/^\d+$/', $valuePart) !== 1) {
                    throw new Http3Exception('Invalid HTTP priority urgency value');
                }

                $parsed = (int) $valuePart;

                if ($parsed < self::MIN_URGENCY || $parsed > self::MAX_URGENCY) {
                    throw new Http3Exception('HTTP priority urgency must be between 0 and 7');
                }

                $urgency = $parsed;

                continue;
            }

            if ($key === 'i') {
                if ($valuePart === null) {
                    $incremental = true;

                    continue;
                }

                if ($valuePart === '?1') {
                    $incremental = true;

                    continue;
                }

                if ($valuePart === '?0') {
                    $incremental = false;

                    continue;
                }

                throw new Http3Exception('Invalid HTTP priority incremental value');
            }
        }

        return new self($urgency, $incremental);
    }

    public function toHeader(): string
    {
        return 'u=' . $this->urgency . ($this->incremental ? ', i' : '');
    }

    /**
     * @return array{urgency: int, incremental: bool}
     */
    public function toArray(): array
    {
        return [
            'urgency' => $this->urgency,
            'incremental' => $this->incremental,
        ];
    }

    /**
     * Splits an RFC 8941 dictionary while respecting quoted strings.
     *
     * @return list<string>
     */
    private static function splitDictionary(string $header): array
    {
        $members = [];
        $current = '';
        $inQuotes = false;
        $escaped = false;
        $length = \strlen($header);

        for ($index = 0; $index < $length; $index++) {
            $char = $header[$index];

            if ($escaped) {
                $current .= $char;
                $escaped = false;

                continue;
            }

            if ($inQuotes && $char === '\\') {
                $current .= $char;
                $escaped = true;

                continue;
            }

            if ($char === '"') {
                $inQuotes = !$inQuotes;
                $current .= $char;

                continue;
            }

            if ($char === ',' && !$inQuotes) {
                $members[] = $current;
                $current = '';

                continue;
            }

            $current .= $char;
        }

        if ($inQuotes) {
            throw new Http3Exception('Malformed HTTP priority header');
        }

        $members[] = $current;

        return $members;
    }
}
