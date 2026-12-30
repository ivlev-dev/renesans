<?php

declare(strict_types=1);

namespace Renesans\Scheduler;

use Renesans\Scheduler\Exception\InvalidCronExpressionException;

final class CronExpression
{
    private const int MAX_SEARCH_DAYS = 3660;

    /** @var array<string, int> */
    private const array MONTH_NAMES = [
        'JAN' => 1,
        'FEB' => 2,
        'MAR' => 3,
        'APR' => 4,
        'MAY' => 5,
        'JUN' => 6,
        'JUL' => 7,
        'AUG' => 8,
        'SEP' => 9,
        'OCT' => 10,
        'NOV' => 11,
        'DEC' => 12,
    ];

    /** @var array<string, int> */
    private const array DOW_NAMES = [
        'SUN' => 0,
        'MON' => 1,
        'TUE' => 2,
        'WED' => 3,
        'THU' => 4,
        'FRI' => 5,
        'SAT' => 6,
    ];

    /** @var array<string, self> */
    private static array $parseCache = [];

    /** @var array<string, \DateTimeZone> */
    private static array $timezoneCache = [];

    private readonly string $expression;

    /** @var list<int> */
    private readonly array $minutes;

    /** @var list<int> */
    private readonly array $hours;

    private readonly int $minuteMask;

    private readonly int $hourMask;

    private readonly int $dayOfMonthMask;

    private readonly int $monthMask;

    private readonly int $dayOfWeekMask;

    private readonly bool $domRestricted;

    private readonly bool $dowRestricted;

    private readonly string $timezone;

    private readonly \DateTimeZone $defaultZone;

    public function __construct(string $expression, ?string $timezone = null)
    {
        $trimmed = \trim($expression);

        if ($trimmed === '') {
            throw new InvalidCronExpressionException('Cron expression must not be empty');
        }

        $parts = \preg_split('/\s+/', $trimmed);

        if ($parts === false || \count($parts) !== 5) {
            throw new InvalidCronExpressionException(
                "Cron expression '{$trimmed}' must contain exactly 5 fields",
            );
        }

        $this->expression = $trimmed;
        $this->timezone = self::validateTimezone($timezone ?? 'UTC');
        $this->defaultZone = self::timezoneObject($this->timezone);
        $this->minuteMask = self::parseField($parts[0], 'minute', 0, 59, [], false, $trimmed);
        $this->hourMask = self::parseField($parts[1], 'hour', 0, 23, [], false, $trimmed);
        $this->dayOfMonthMask = self::parseField($parts[2], 'day of month', 1, 31, [], true, $trimmed);
        $this->monthMask = self::parseField($parts[3], 'month', 1, 12, self::MONTH_NAMES, false, $trimmed);
        $rawDaysOfWeekMask = self::parseField(
            $parts[4],
            'day of week',
            0,
            7,
            self::DOW_NAMES,
            true,
            $trimmed,
        );
        $this->dayOfWeekMask = ($rawDaysOfWeekMask & 0x7F)
            | (($rawDaysOfWeekMask & (1 << 7)) !== 0 ? 1 : 0);
        $this->minutes = self::maskToValues($this->minuteMask);
        $this->hours = self::maskToValues($this->hourMask);
        $this->domRestricted = !self::isWildcardField($parts[2]);
        $this->dowRestricted = !self::isWildcardField($parts[4]);
    }

    public static function parse(string $expression, ?string $timezone = null): self
    {
        $key = ($timezone ?? 'UTC') . "\0" . \trim($expression);
        $cached = self::$parseCache[$key] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        $parsed = new self($expression, $timezone);

        if (\count(self::$parseCache) >= 128) {
            \array_shift(self::$parseCache);
        }

        self::$parseCache[$key] = $parsed;

        return $parsed;
    }

    public static function flushCaches(): void
    {
        self::$parseCache = [];
        self::$timezoneCache = [];
    }

    public function expression(): string
    {
        return $this->expression;
    }

    public function timezone(): string
    {
        return $this->timezone;
    }

    public function __toString(): string
    {
        return $this->expression;
    }

    public function matches(\DateTimeInterface|int $timestamp, ?string $timezone = null): bool
    {
        $tz = $this->resolveTimezone($timezone);

        if ($timestamp instanceof \DateTimeInterface) {
            $dateTime = $timestamp->getTimezone()->getName() === $tz->getName()
                ? $timestamp
                : \DateTimeImmutable::createFromInterface($timestamp)->setTimezone($tz);

            return $this->matchesDateTime($dateTime);
        }

        if ($tz->getName() === 'UTC') {
            return $this->matchesFields(
                (int) \gmdate('n', $timestamp),
                (int) \gmdate('j', $timestamp),
                (int) \gmdate('w', $timestamp),
                (int) \gmdate('G', $timestamp),
                (int) \gmdate('i', $timestamp),
            );
        }

        return $this->matchesDateTime(self::toDateTime($timestamp, $tz));
    }

    public function nextRunAfter(\DateTimeInterface|int $timestamp, ?string $timezone = null): \DateTimeImmutable
    {
        $tz = $this->resolveTimezone($timezone);
        $start = self::toDateTime($timestamp, $tz);
        $startTs = $start->getTimestamp();
        $firstCandidateTs = \intdiv($startTs, 60) * 60 + 60;
        $firstCandidate = (new \DateTimeImmutable('@' . $firstCandidateTs))->setTimezone($tz);
        $firstDate = $firstCandidate->format('Y-m-d');
        $firstWallMinute = (int) $firstCandidate->format('G') * 60 + (int) $firstCandidate->format('i');
        $utc = new \DateTimeZone('UTC');
        $dayTs = (new \DateTimeImmutable($firstDate . ' 00:00:00', $utc))->getTimestamp();

        for ($offset = 0; $offset <= self::MAX_SEARCH_DAYS; $offset++, $dayTs += 86400) {
            $month = (int) \gmdate('n', $dayTs);

            if (($this->monthMask & (1 << $month)) === 0) {
                continue;
            }

            $dom = (int) \gmdate('j', $dayTs);
            $dow = (int) \gmdate('w', $dayTs);

            if (!$this->dayMaskMatches($dom, $dow)) {
                continue;
            }

            $date = \gmdate('Y-m-d', $dayTs);
            $dayAnchor = null;
            $minimumWallMinute = null;
            $offsets = [0];

            if ($tz->getName() !== 'UTC') {
                $dayAnchor = new \DateTimeImmutable($date . ' 00:00:00', $tz);
                $dayStartOffset = $dayAnchor->getOffset();
                $dayEndOffset = $dayAnchor->setTime(23, 59, 59)->getOffset();
                $offsets = [$dayStartOffset];

                if ($dayEndOffset !== $dayStartOffset || $dayAnchor->modify('+1 day')->getOffset() !== $dayStartOffset) {
                    $dayStartTs = $dayAnchor->getTimestamp();
                    $transitions = $tz->getTransitions($dayStartTs - 3600, $dayStartTs + 90000);

                    $offsets = [];

                    foreach ($transitions as $transition) {
                        $offsets[$transition['offset']] = $transition['offset'];
                    }

                    $offsets = $offsets === [] ? [$dayStartOffset] : \array_values($offsets);
                }

                if ($date === $firstDate && $dayEndOffset === $dayStartOffset) {
                    $minimumWallMinute = $firstWallMinute;
                }
            } elseif ($date === $firstDate) {
                $minimumWallMinute = $firstWallMinute;
            }

            $best = $this->findCandidateOnDay(
                $dayTs,
                $date,
                $tz,
                $offsets,
                $minimumWallMinute,
                $firstCandidateTs,
                $startTs,
            );

            if ($best !== null) {
                return $best->setTimezone($tz);
            }
        }

        throw new InvalidCronExpressionException(
            "Cron expression '{$this->expression}' has no upcoming run",
        );
    }

    public function nextRunTimestampAfter(\DateTimeInterface|int $timestamp, ?string $timezone = null): int
    {
        return $this->nextRunAfter($timestamp, $timezone)->getTimestamp();
    }

    /**
     * @param list<int> $offsets
     */
    /**
     * @param list<int> $offsets
     */
    private function findCandidateOnDay(
        int $dayTs,
        string $date,
        \DateTimeZone $tz,
        array $offsets,
        ?int $minimumWallMinute,
        int $firstCandidateTs,
        int $startTs,
    ): ?\DateTimeImmutable {
        $bestTs = null;
        $singleOffset = \count($offsets) === 1;

        foreach ($this->hours as $hour) {
            foreach ($this->minutes as $minute) {
                $wallMinute = $hour * 60 + $minute;

                if ($minimumWallMinute !== null && $wallMinute < $minimumWallMinute) {
                    continue;
                }

                $expected = $singleOffset ? '' : \sprintf('%s %02d:%02d', $date, $hour, $minute);
                $wallTs = $dayTs + $wallMinute * 60;

                foreach ($offsets as $offset) {
                    $candidateTs = $wallTs - $offset;

                    if ($candidateTs < $firstCandidateTs || $candidateTs <= $startTs) {
                        continue;
                    }

                    if ($bestTs !== null && $candidateTs >= $bestTs) {
                        continue;
                    }

                    if ($singleOffset) {
                        return (new \DateTimeImmutable('@' . $candidateTs))->setTimezone($tz);
                    }

                    $candidate = (new \DateTimeImmutable('@' . $candidateTs))->setTimezone($tz);

                    if ($candidate->format('Y-m-d H:i') !== $expected) {
                        continue;
                    }

                    if (!$this->matchesDateTime($candidate)) {
                        continue;
                    }

                    $bestTs = $candidateTs;
                }
            }
        }

        if ($bestTs === null) {
            return null;
        }

        return (new \DateTimeImmutable('@' . $bestTs))->setTimezone($tz);
    }

    private function matchesDateTime(\DateTimeInterface $dateTime): bool
    {
        return $this->matchesFields(
            (int) $dateTime->format('n'),
            (int) $dateTime->format('j'),
            (int) $dateTime->format('w'),
            (int) $dateTime->format('G'),
            (int) $dateTime->format('i'),
        );
    }

    private function matchesFields(int $month, int $dom, int $dow, int $hour, int $minute): bool
    {
        if (($this->monthMask & (1 << $month)) === 0) {
            return false;
        }

        if (!$this->dayMaskMatches($dom, $dow)) {
            return false;
        }

        if (($this->hourMask & (1 << $hour)) === 0) {
            return false;
        }

        return ($this->minuteMask & (1 << $minute)) !== 0;
    }

    private function dayMaskMatches(int $dom, int $dow): bool
    {
        $domMatch = ($this->dayOfMonthMask & (1 << $dom)) !== 0;
        $dowMatch = ($this->dayOfWeekMask & (1 << $dow)) !== 0;

        if ($this->domRestricted && $this->dowRestricted) {
            return $domMatch || $dowMatch;
        }

        if ($this->domRestricted) {
            return $domMatch;
        }

        if ($this->dowRestricted) {
            return $dowMatch;
        }

        return true;
    }

    private function resolveTimezone(?string $timezone): \DateTimeZone
    {
        if ($timezone === null || $timezone === $this->timezone) {
            return $this->defaultZone;
        }

        return self::timezoneObject(self::validateTimezone($timezone));
    }

    private static function toDateTime(\DateTimeInterface|int $timestamp, \DateTimeZone $timezone): \DateTimeImmutable
    {
        if ($timestamp instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($timestamp)->setTimezone($timezone);
        }

        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone($timezone);
    }

    private static function validateTimezone(string $timezone): string
    {
        if (\trim($timezone) === '') {
            throw new InvalidCronExpressionException('Timezone must not be empty');
        }

        self::timezoneObject($timezone);

        return $timezone;
    }

    private static function timezoneObject(string $timezone): \DateTimeZone
    {
        $cached = self::$timezoneCache[$timezone] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        try {
            $zone = new \DateTimeZone($timezone);
        } catch (\Throwable $error) {
            throw new InvalidCronExpressionException("Invalid timezone '{$timezone}'", 0, $error);
        }

        if (\count(self::$timezoneCache) >= 64) {
            \array_shift(self::$timezoneCache);
        }

        self::$timezoneCache[$timezone] = $zone;

        return $zone;
    }

    private static function isWildcardField(string $field): bool
    {
        return \in_array($field, ['*', '?', '*/1'], true);
    }

    /**
     * @param array<string, int> $names
     */
    private static function parseField(
        string $field,
        string $label,
        int $min,
        int $max,
        array $names,
        bool $allowQuestion,
        string $expression,
    ): int {
        if ($field === '') {
            throw new InvalidCronExpressionException(
                "Cron expression '{$expression}' has an empty {$label} field",
            );
        }

        if ($field === '?') {
            if (!$allowQuestion) {
                throw new InvalidCronExpressionException(
                    "Cron expression '{$expression}' does not allow '?' in the {$label} field",
                );
            }

            return ((1 << ($max - $min + 1)) - 1) << $min;
        }

        $mask = 0;

        foreach (\explode(',', $field) as $item) {
            if ($item === '') {
                throw new InvalidCronExpressionException(
                    "Cron expression '{$expression}' has an empty list item in the {$label} field",
                );
            }

            $mask |= self::parseItem($item, $label, $min, $max, $names, $expression);
        }

        return $mask;
    }

    /**
     * @param array<string, int> $names
     */
    private static function parseItem(
        string $item,
        string $label,
        int $min,
        int $max,
        array $names,
        string $expression,
    ): int {
        $step = 1;
        $base = $item;

        if (\str_contains($item, '/')) {
            $parts = \explode('/', $item);

            if (\count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
                throw new InvalidCronExpressionException(
                    "Invalid step '{$item}' in the {$label} field of cron expression '{$expression}'",
                );
            }

            $base = $parts[0];

            if (\preg_match('/^\d+$/', $parts[1]) !== 1 || (int) $parts[1] < 1) {
                throw new InvalidCronExpressionException(
                    "Invalid step '{$parts[1]}' in the {$label} field of cron expression '{$expression}'",
                );
            }

            $step = (int) $parts[1];
        }

        if ($base === '?') {
            throw new InvalidCronExpressionException(
                "Invalid value '{$item}' in the {$label} field of cron expression '{$expression}'",
            );
        }

        if ($base === '*') {
            $start = $min;
            $end = $max;
        } elseif (\str_contains($base, '-')) {
            $range = \explode('-', $base);

            if (\count($range) !== 2 || $range[0] === '' || $range[1] === '') {
                throw new InvalidCronExpressionException(
                    "Invalid range '{$base}' in the {$label} field of cron expression '{$expression}'",
                );
            }

            $start = self::parseValue($range[0], $label, $min, $max, $names, $expression);
            $end = self::parseValue($range[1], $label, $min, $max, $names, $expression);

            if ($start > $end) {
                throw new InvalidCronExpressionException(
                    "Invalid range '{$base}' in the {$label} field of cron expression '{$expression}'",
                );
            }
        } else {
            $start = self::parseValue($base, $label, $min, $max, $names, $expression);
            $end = \str_contains($item, '/') ? $max : $start;
        }

        $mask = 0;

        for ($value = $start; $value <= $end; $value += $step) {
            $mask |= 1 << $value;
        }

        return $mask;
    }

    /**
     * @param array<string, int> $names
     */
    private static function parseValue(
        string $token,
        string $label,
        int $min,
        int $max,
        array $names,
        string $expression,
    ): int {
        $upper = \strtoupper($token);

        if (isset($names[$upper])) {
            $value = $names[$upper];
        } elseif (\preg_match('/^\d+$/', $token) === 1) {
            $value = (int) $token;
        } else {
            throw new InvalidCronExpressionException(
                "Invalid value '{$token}' in the {$label} field of cron expression '{$expression}'",
            );
        }

        if ($value < $min || $value > $max) {
            throw new InvalidCronExpressionException(
                "Value '{$token}' is out of range {$min}-{$max} in the {$label} field of cron expression '{$expression}'",
            );
        }

        return $value;
    }

    /**
     * @return list<int>
     */
    private static function maskToValues(int $mask): array
    {
        $values = [];

        for ($value = 0; $value <= 60; $value++) {
            if (($mask & (1 << $value)) !== 0) {
                $values[] = (int) $value;
            }
        }

        return $values;
    }
}
