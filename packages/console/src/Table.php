<?php

declare(strict_types=1);

namespace Renesans\Console;

final class Table
{
    /** @var list<string> */
    private array $headers;

    /** @var list<list<string>> */
    private array $rows = [];

    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    public function __construct(array $headers = [], array $rows = [])
    {
        $this->headers = [];

        foreach ($headers as $header) {
            $this->headers[] = (string) $header;
        }

        $this->setRows($rows);
    }

    /**
     * @param list<string> $headers
     */
    public function setHeaders(array $headers): self
    {
        $this->headers = [];

        foreach ($headers as $header) {
            $this->headers[] = (string) $header;
        }

        return $this;
    }

    /**
     * @param list<string> $row
     */
    public function addRow(array $row): self
    {
        $cells = [];

        foreach ($row as $cell) {
            $cells[] = (string) $cell;
        }

        $this->rows[] = $cells;

        return $this;
    }

    /**
     * @param list<list<string>> $rows
     */
    public function setRows(array $rows): self
    {
        $this->rows = [];

        foreach ($rows as $row) {
            $this->addRow($row);
        }

        return $this;
    }

    public function render(Output $output): void
    {
        $columnCount = count($this->headers);

        foreach ($this->rows as $row) {
            $columnCount = max($columnCount, count($row));
        }

        if ($columnCount === 0) {
            return;
        }

        $widths = array_fill(0, $columnCount, 0);

        if ($this->headers !== []) {
            foreach ($this->headers as $index => $header) {
                $widths[$index] = max($widths[$index], self::width($header));
            }
        }

        foreach ($this->rows as $row) {
            foreach ($row as $index => $cell) {
                $widths[$index] = max($widths[$index], self::width($cell));
            }
        }

        $border = '+' . implode('+', array_map(static fn (int $width): string => str_repeat('-', $width + 2), $widths)) . '+';

        $output->writeln($border);

        if ($this->headers !== []) {
            $output->writeln(self::formatRow($this->headers, $widths, $columnCount));
            $output->writeln($border);
        }

        foreach ($this->rows as $row) {
            $output->writeln(self::formatRow($row, $widths, $columnCount));
        }

        $output->writeln($border);
    }

    /**
     * @param list<string> $cells
     * @param array<int, int> $widths
     */
    private static function formatRow(array $cells, array $widths, int $columnCount): string
    {
        $parts = [];

        for ($index = 0; $index < $columnCount; $index++) {
            $cell = $cells[$index] ?? '';
            $parts[] = ' ' . self::pad($cell, $widths[$index]) . ' ';
        }

        return '|' . implode('|', $parts) . '|';
    }

    private static function width(string $value): int
    {
        if (function_exists('mb_strwidth')) {
            return mb_strwidth($value, 'UTF-8');
        }

        return strlen($value);
    }

    private static function pad(string $value, int $width): string
    {
        $padding = max(0, $width - self::width($value));

        return $value . str_repeat(' ', $padding);
    }
}
