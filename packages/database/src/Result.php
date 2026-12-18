<?php

declare(strict_types=1);

namespace Renesans\Database;

final class Result
{
    /**
     * @var list<array<string, mixed>>
     */
    private readonly array $rows;

    /**
     * @param array<int|string, array<string, mixed>> $rows
     */
    public function __construct(
        array $rows = [],
        private readonly int $affectedRows = 0,
        private readonly ?string $lastInsertId = null,
    ) {
        $this->rows = array_is_list($rows) ? $rows : array_values($rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(): array
    {
        return $this->rows;
    }

    public function rowCount(): int
    {
        return count($this->rows);
    }

    public function affectedRows(): int
    {
        return $this->affectedRows;
    }

    public function lastInsertId(): ?string
    {
        return $this->lastInsertId;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function first(): ?array
    {
        return $this->rows[0] ?? null;
    }

    public function scalar(): mixed
    {
        $row = $this->first();

        if ($row === null) {
            return null;
        }

        $values = array_values($row);

        return $values[0] ?? null;
    }

    /**
     * @return list<mixed>
     */
    public function column(int $index = 0): array
    {
        $result = [];

        foreach ($this->rows as $row) {
            $values = array_values($row);

            if (array_key_exists($index, $values)) {
                $result[] = $values[$index];
            }
        }

        return $result;
    }
}
