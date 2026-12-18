<?php

declare(strict_types=1);

namespace Renesans\Console;

use InvalidArgumentException;

final class ProgressBar
{
    private const BAR_WIDTH = 10;

    private readonly Output $output;

    private int $max;

    private int $progress = 0;

    private bool $finished = false;

    public function __construct(Output $output, int $max = 0)
    {
        self::validateMax($max);

        $this->output = $output;
        $this->max = $max;
    }

    public function start(?int $max = null): void
    {
        if ($max !== null) {
            self::validateMax($max);
            $this->max = $max;
        }

        $this->progress = 0;
        $this->finished = false;

        if ($this->shouldAnimate()) {
            $this->draw(false);
        }
    }

    public function advance(int $step = 1): void
    {
        if ($step < 0) {
            throw new InvalidArgumentException('Progress step cannot be negative');
        }

        $this->progress = $this->clamp($this->progress + $step);

        if ($this->shouldAnimate() && !$this->finished) {
            $this->draw(false);
        }
    }

    public function setProgress(int $progress): void
    {
        if ($progress < 0) {
            throw new InvalidArgumentException('Progress cannot be negative');
        }

        $this->progress = $this->clamp($progress);

        if ($this->shouldAnimate() && !$this->finished) {
            $this->draw(false);
        }
    }

    public function finish(): void
    {
        if ($this->finished) {
            return;
        }

        $this->finished = true;
        $this->progress = $this->max > 0 ? $this->max : $this->progress;

        if ($this->output->isQuiet()) {
            return;
        }

        if ($this->shouldAnimate()) {
            $this->draw(true);
        } else {
            $this->output->writeln($this->renderLine());
        }
    }

    public function getProgress(): int
    {
        return $this->progress;
    }

    public function getMax(): int
    {
        return $this->max;
    }

    private function shouldAnimate(): bool
    {
        return $this->output->isDecorated() && !$this->output->isQuiet();
    }

    private function draw(bool $newline): void
    {
        $this->output->write("\r" . $this->renderLine() . ($newline ? \PHP_EOL : ''));
    }

    private function renderLine(): string
    {
        $percent = $this->percent();
        $filled = (int) floor(self::BAR_WIDTH * $percent / 100);

        if ($percent < 100) {
            $bar = str_repeat('=', $filled) . '>' . str_repeat(' ', self::BAR_WIDTH - $filled - 1);
        } else {
            $bar = str_repeat('=', self::BAR_WIDTH);
        }

        return '[' . $bar . '] ' . $percent . '%';
    }

    private function percent(): int
    {
        if ($this->max <= 0) {
            return $this->progress > 0 || $this->finished ? 100 : 0;
        }

        $percent = (int) floor($this->progress * 100 / $this->max);

        return max(0, min(100, $percent));
    }

    private function clamp(int $progress): int
    {
        if ($this->max > 0 && $progress > $this->max) {
            return $this->max;
        }

        return $progress;
    }

    private static function validateMax(int $max): void
    {
        if ($max < 0) {
            throw new InvalidArgumentException('Progress bar maximum cannot be negative');
        }
    }
}
