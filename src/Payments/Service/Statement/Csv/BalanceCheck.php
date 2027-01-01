<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

/**
 * Compares the amounts with the running balance of the same file. Statements run up or down and may
 * print the balance only once a day; missing rows break the chain without proving anything.
 */
final class BalanceCheck
{
    /** Links whose balances confirm the amounts. */
    public int $confirmed = 0;

    /** The balances say that money in is money out and the other way round. */
    public bool $isInverted = false;

    /** @var list<int> rows whose sign the balance contradicts */
    public array $contradicted = [];

    /** @var array<int, true> rows that the balances prove to be in them */
    public array $included = [];

    /** @var array<int, true> rows that the balances seem to leave out, as money that is only announced */
    public array $leftOut = [];

    /**
     * @param list<array{0: ?int, 1: ?int, 2?: string}> $rows amount and balance, null where there is none or it cannot be read; and the day
     */
    public function __construct(array $rows)
    {
        $best = $this->links($rows, true);
        $other = $this->links($rows, false);
        // The order of the rows is the one that the balances confirm; when they confirm none, look at the
        // one that contradicts the signs.
        if ($other[0] > $best[0] || ($other[0] === $best[0] && (0 === $best[0] ? $other[1] > $best[1] : $other[1] < $best[1]))) {
            $best = $other;
            $rows = array_reverse($rows, true);
        }
        [$this->confirmed, $opposite, $this->contradicted] = $best;
        $this->isInverted = $opposite > 1 && $opposite > $this->confirmed;
        if ($this->confirmed > 0) {
            $this->findLeftOut($rows);
        }
    }

    /**
     * @param array<int, array{0: ?int, 1: ?int, 2?: string}> $rows the oldest first
     */
    private function findLeftOut(array $rows): void
    {
        $steps = $this->steps($rows);
        $broken = array_filter($steps, static fn (array $step): bool => $step[1] !== $step[2]);
        $isMostlyRight = 3 * \count($broken) <= \count($steps);
        foreach ($steps as $n => [$positions, $difference, $sum]) {
            if ($difference === $sum) {
                $this->included += array_fill_keys($positions, true);
                continue;
            }
            // One row too many explains the difference; of equal ones nobody knows which. Or the balance goes on behind them.
            $extra = array_filter($positions, static fn (int $i): bool => $rows[$i][0] === $sum - $difference);
            $next = $steps[$n + 1] ?? null;
            if (0 === $difference || ($isMostlyRight && (null === $next || $difference + $next[1] === $next[2]))) {
                $extra = $positions;
            }
            $this->leftOut += array_fill_keys($extra, true);
        }

        // No balance, where almost every row has one or after the last day that has one.
        $bare = array_filter($rows, static fn (array $row): bool => null === $row[1] && null !== $row[0]);
        $newest = max(['', ...array_map(static fn (array $row): string => $row[2] ?? '', array_diff_key($rows, $bare))]);
        foreach (array_diff_key($bare, $this->included) as $i => $row) {
            if (($row[2] ?? '') > $newest || 4 * \count($bare) <= \count($rows)) {
                $this->leftOut[$i] = true;
            }
        }
    }

    /**
     * From one balance to the next: the rows between them, and how the balance and the amounts changed. Some banks
     * print the balance at the end of the day in every row of it.
     *
     * @param array<int, array{0: ?int, 1: ?int, 2?: string}> $rows
     *
     * @return list<array{list<int>, int, int}>
     */
    private function steps(array $rows): array
    {
        $steps = [];
        $balance = $day = null;
        $positions = [];
        $sum = 0;
        foreach ($rows as $i => $row) {
            if ([] === $positions && null !== $balance && null !== $row[0] && $row[1] === $balance && ($row[2] ?? '') === $day) {
                $last = array_key_last($steps);
                if (null !== $last) {
                    $steps[$last][0][] = $i;
                    $steps[$last][2] += $row[0];
                }
                continue;
            }
            $positions[] = $i;
            $sum = null === $row[0] || null === $sum ? null : $sum + $row[0];
            if (null !== $row[1]) {
                if (null !== $balance && null !== $sum) {
                    $steps[] = [$positions, $row[1] - $balance, $sum];
                }
                [$balance, $day, $positions, $sum] = [$row[1], $row[2] ?? '', [], 0];
            }
        }

        return $steps;
    }

    /**
     * @param list<array{0: ?int, 1: ?int, 2?: string}> $rows
     *
     * @return array{int, int, list<int>} confirmed links, contradicted links, contradicted rows
     */
    private function links(array $rows, bool $isAscending): array
    {
        $confirmed = 0;
        $opposite = 0;
        $contradicted = [];
        $balance = null;
        $sum = 0;
        $between = [];
        foreach ($rows as $i => [$amount, $current]) {
            if ($isAscending) {
                $sum = null === $amount || null === $sum ? null : $sum + $amount;
                $between[] = $i;
            }
            if (null !== $current) {
                if (null !== $balance && null !== $sum && (0 !== $sum || \count($between) > 1)) {
                    $difference = $isAscending ? $current - $balance : $balance - $current;
                    $total = $isAscending ? $i : $between[0];
                    if ($difference === $sum) {
                        $confirmed += 0 === $sum ? 0 : 1;
                    } elseif (\count($between) > 1 && $difference === $rows[$total][0]) {
                        // Only the row with the balance moved money: the others are the payments inside it.
                        ++$confirmed;
                        array_push($contradicted, ...array_diff($between, [$total]));
                    } elseif ($difference === -$sum) {
                        ++$opposite;
                        array_push($contradicted, ...$between);
                    }
                }
                $balance = $current;
                $sum = 0;
                $between = [];
            }
            if (!$isAscending) {
                $sum = null === $amount || null === $sum ? null : $sum + $amount;
                $between[] = $i;
            }
        }

        return [$confirmed, $opposite, $contradicted];
    }
}
