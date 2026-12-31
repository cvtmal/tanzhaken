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

    /**
     * @param list<array{?int, ?int}> $rows amount and balance; null where there is none or it cannot be read
     */
    public function __construct(array $rows)
    {
        $best = $this->links($rows, true);
        $other = $this->links($rows, false);
        // The order of the rows is the one that the balances confirm; when they confirm none, look at the
        // one that contradicts the signs.
        if ($other[0] > $best[0] || ($other[0] === $best[0] && (0 === $best[0] ? $other[1] > $best[1] : $other[1] < $best[1]))) {
            $best = $other;
        }
        [$this->confirmed, $opposite, $this->contradicted] = $best;
        $this->isInverted = $opposite > 1 && $opposite > $this->confirmed;
    }

    /**
     * @param list<array{?int, ?int}> $rows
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
                if (null !== $balance && null !== $sum && 0 !== $sum) {
                    $difference = $isAscending ? $current - $balance : $balance - $current;
                    $total = $isAscending ? $i : $between[0];
                    if ($difference === $sum) {
                        ++$confirmed;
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
