<?php

declare(strict_types=1);

namespace Renesans\Observability\Metrics\Internal;

use InvalidArgumentException;

final class BoundedLabelSet
{
    /**
     * @var array<string, true>
     */
    private array $accepted = [];

    public function __construct(
        private readonly int $maxLabels,
        private readonly string $overflowLabel,
        private readonly int $maxLength,
    ) {
        if ($maxLabels < 1) {
            throw new InvalidArgumentException('Maximum label cardinality must be at least 1');
        }

        if ($overflowLabel === '') {
            throw new InvalidArgumentException('Overflow label must not be empty');
        }

        if ($maxLength < 1) {
            throw new InvalidArgumentException('Maximum label length must be at least 1');
        }

        $this->accepted[$overflowLabel] = true;
    }

    public function label(string $value): string
    {
        $normalized = self::truncate($value, $this->maxLength);

        if (isset($this->accepted[$normalized])) {
            return $normalized;
        }

        if (count($this->accepted) >= $this->maxLabels) {
            return $this->overflowLabel;
        }

        $this->accepted[$normalized] = true;

        return $normalized;
    }

    private static function truncate(string $value, int $maxLength): string
    {
        if (strlen($value) <= $maxLength) {
            return $value;
        }

        $truncated = substr($value, 0, $maxLength);

        while ($truncated !== '' && preg_match('//u', $truncated) !== 1) {
            $truncated = substr($truncated, 0, -1);
        }

        return $truncated;
    }
}
