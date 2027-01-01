<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

use App\Payments\Service\Statement\StateText;

/**
 * What a first pass over all rows of a table learned: notations, signs, and the values of short columns.
 */
final class Profile
{
    private const MAX_VALUES = 12;

    public readonly Amounts $amounts;
    public readonly IbanColumns $ibans;

    /** @var list<int> */
    private readonly array $signedColumns;

    /** @var list<int> */
    private readonly array $debitColumns;

    /** @var list<int> */
    private readonly array $directionColumns;

    /** @var array<int, Dates> */
    public array $dates = [];

    /** @var array<int, int> by date column: rows with an amount and a date */
    public array $dated = [];

    /** @var array<int, int> by date column: rows with an amount and something else there, but not "pending" */
    public array $undated = [];

    /** @var array<int, array<string, int>|false> how often each value of a column is there; false when there are many */
    private array $values = [];

    /** @var array<int, array{int, int}> negative and positive numbers by amount column */
    private array $signs = [];

    /** @var array<int, int> how many rows have this many cells */
    private array $widths = [];

    /** @var array<int, int> the same with empty cells at the end */
    private array $cells = [];

    /** @var list<int> */
    private readonly array $dateColumns;

    /** @var list<int> */
    private readonly array $amountColumns;

    /** @var list<int> */
    private readonly array $moneyColumns;

    /** Two amount columns of one row say something different. */
    public bool $hasTwoAmounts = false;

    public int $rows = 0;

    /** Some row has a date and something in an amount column that is no amount. */
    public bool $hasUnreadableAmounts = false;

    public function __construct(Columns $columns)
    {
        $this->amounts = new Amounts();
        $this->ibans = new IbanColumns($columns);
        $this->signedColumns = $columns->all(Role::Amount);
        $this->debitColumns = $columns->all(Role::Debit);
        $this->directionColumns = $columns->all(Role::Direction);
        $this->dateColumns = $columns->all(Role::Booking, Role::Date, Role::Value, Role::Trade);
        $this->amountColumns = $columns->all(Role::Amount, Role::Credit, Role::Debit, Role::Direction);
        $this->moneyColumns = [...$this->amountColumns, ...$columns->all(Role::Balance, Role::Detail)];
        foreach ($this->dateColumns as $i) {
            $this->dates[$i] = new Dates($columns->isDayFirst);
            $this->dated[$i] = 0;
            $this->undated[$i] = 0;
        }
    }

    /**
     * @param list<string> $row
     */
    public function observe(array $row): void
    {
        foreach ($this->moneyColumns as $i) {
            $this->amounts->observe($row[$i] ?? '');
        }

        if (\count($this->signedColumns) > 1) {
            $digits = array_map(static fn (int $i): string => (string) preg_replace('/\D/', '', $row[$i] ?? ''), $this->signedColumns);
            $this->hasTwoAmounts = $this->hasTwoAmounts || \count(array_unique(array_filter($digits, static fn (string $d): bool => '' !== $d))) > 1;
        }

        $isBooking = $isMoneyOut = false;
        foreach ($this->amountColumns as $i) {
            $cell = $row[$i] ?? '';
            if ('' !== $cell && Amounts::looksLikeAmount($cell)) {
                $isBooking = true;
                $this->signs[$i] ??= [0, 0];
                if (preg_match('/[1-9]/', $cell)) {
                    $isNegative = 1 === preg_match('/^\D*[-\x{2212}\x{2013}]|\d ?[-\x{2212}]$/u', $cell);
                    ++$this->signs[$i][$isNegative ? 0 : 1];
                    $isMoneyOut = $isMoneyOut || $isNegative || \in_array($i, $this->debitColumns, true);
                }
            }
        }
        if (!$isBooking) {
            $this->hasUnreadableAmounts = $this->hasUnreadableAmounts || CsvText::hasRowInside($row)
                || (array_any($this->amountColumns, static fn (int $i): bool => '' !== ($row[$i] ?? ''))
                    && array_any($this->dateColumns, static fn (int $i): bool => Dates::looksLikeDate($row[$i] ?? '')));

            return;
        }

        ++$this->rows;
        $isMoneyOut = $isMoneyOut || array_any($this->directionColumns, static fn (int $i): bool => -1 === Words::direction($row[$i] ?? ''));
        $this->ibans->observe($row, $isMoneyOut);
        $width = \count($row);
        $this->cells[$width] = ($this->cells[$width] ?? 0) + 1;
        while ($width > 0 && '' === $row[$width - 1]) {
            --$width;
        }
        $this->widths[$width] = ($this->widths[$width] ?? 0) + 1;
        foreach ($this->dateColumns as $i) {
            $this->dates[$i]->observe($row[$i] ?? '');
            $cell = $row[$i] ?? '';
            if (Dates::looksLikeDate($cell)) {
                ++$this->dated[$i];
            } elseif ('' !== $cell && false !== StateText::isBooked($cell)) {
                ++$this->undated[$i];
            }
        }
        foreach ($row as $i => $cell) {
            $values = $this->values[$i] ?? [];
            if ('' !== $cell && false !== $values) {
                $values[$cell] = ($values[$cell] ?? 0) + 1;
                $this->values[$i] = \count($values) > self::MAX_VALUES || \strlen($cell) > 60 ? false : $values;
            }
        }
    }

    /**
     * The different values of a column, or null when it is empty or has too many to be a code.
     *
     * @return non-empty-list<string>|null
     */
    public function values(int $column): ?array
    {
        $values = $this->values[$column] ?? false;

        return false === $values || [] === $values ? null : array_map(strval(...), array_keys($values));
    }

    /**
     * Almost every row has one of a few values there.
     */
    public function isUsuallyFilled(int $column): bool
    {
        $values = $this->values[$column] ?? false;

        return false !== $values && 2 * array_sum($values) > $this->rows;
    }

    /**
     * The values of a column that set some rows apart from most others, '' for an empty cell.
     *
     * @return list<string>
     */
    public function rareValues(int $column): array
    {
        $values = $this->values[$column] ?? [];
        if (false === $values) {
            return [];
        }
        $values['-'] = ($values['-'] ?? 0) + $this->rows - array_sum($values);
        $values = array_filter($values);
        $usual = \count($values) > 1 ? array_keys($values, max($values), true) : array_keys($values);

        // Of as many with and without a mark, those with it are the special ones.
        return array_map(static fn (int|string $value): string => '-' === $value ? '' : (string) $value, array_keys(array_diff_key($values, [1 === \count($usual) ? $usual[0] : '-' => 0])));
    }

    public function negatives(int $column): int
    {
        return $this->signs[$column][0] ?? 0;
    }

    public function positives(int $column): int
    {
        return $this->signs[$column][1] ?? 0;
    }

    /**
     * How many cells most rows have, empty ones included.
     */
    public function usualCells(): int
    {
        arsort($this->cells);

        return array_key_first($this->cells) ?? 0;
    }

    /**
     * Cells up to here belong to columns even without a header: at least half of the rows have them.
     */
    public function usualWidth(): int
    {
        krsort($this->widths);
        $seen = 0;
        foreach ($this->widths as $width => $count) {
            $seen += $count;
            if (2 * $seen >= $this->rows) {
                return $width;
            }
        }

        return 0;
    }
}
