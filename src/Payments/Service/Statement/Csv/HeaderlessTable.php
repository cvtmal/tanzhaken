<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

/**
 * Finds the columns of an export without a header row (Raiffeisen ELBA, BAWAG, easybank) by their values.
 */
final class HeaderlessTable
{
    /**
     * @param list<list<string>> $rows the first rows of the file, without empty ones
     */
    public static function columns(array $rows): ?Columns
    {
        // The old Consorsbank export starts with "holder;Girokonto (number);balance" and has euro accounts only.
        $isConsorsbank = 1 === preg_match('/^\p{L}[\p{L}-]*konto \(\d{6,10}\)$/u', $rows[0][1] ?? '');
        if ($isConsorsbank) {
            array_shift($rows);
        }
        if ([] === $rows) {
            return null;
        }
        $widths = array_count_values(array_map(\count(...), $rows));
        arsort($widths);
        $width = array_key_first($widths);
        if ($width < 4 || 10 * $widths[$width] < 9 * \count($rows)) {
            return null;
        }
        $rows = array_values(array_filter($rows, static fn (array $row): bool => \count($row) === $width));

        $roles = [];
        $amounts = [];
        $hasText = false;
        for ($i = 0; $i < $width; ++$i) {
            $cells = array_values(array_filter(array_column($rows, $i), static fn (string $cell): bool => '' !== $cell));
            $isFull = \count($cells) === \count($rows);
            if ([] === $cells) {
                continue;
            }
            if (array_all($cells, Dates::looksLikeDate(...))) {
                if ($isFull) {
                    $roles[$i] = \in_array(Role::Booking, $roles, true) ? Role::Value : Role::Booking;
                } else {
                    $roles[$i] = Role::Ignored;
                }
            } elseif (array_all($cells, Amounts::looksLikeAmount(...))) {
                if (!$isFull) {
                    // Two half-filled columns for money in and out: without names nobody can tell which is which.
                    return null;
                }
                $amounts[] = $i;
            } elseif ($isFull && array_all($cells, Currency::isCode(...))) {
                $roles[$i] = Role::Currency;
            } elseif (array_all($cells, static fn (string $cell): bool => 1 === preg_match('/^[A-Z]{2}\d{2}[A-Z0-9 ]{11,38}$/D', $cell))) {
                $roles[$i] = Role::SomeIban;
            } else {
                $hasText = true;
            }
        }

        $balance = null;
        if (2 === \count($amounts)) {
            $balance = self::balance($rows, $amounts);
            $amounts = null === $balance ? [] : array_diff($amounts, [$balance]);
        }
        // Whole numbers could be anything, unless the balance proves them.
        if (1 !== \count($amounts) || (null === $balance && !array_any(array_column($rows, reset($amounts)), Amounts::hasCents(...)))
            || !$hasText || !\in_array(Role::Booking, $roles, true)
            || (!$isConsorsbank && [] === array_intersect([Role::Currency->name, Role::SomeIban->name], array_map(static fn (Role $r): string => $r->name, $roles)))) {
            return null;
        }
        $roles[reset($amounts)] = Role::Amount;
        if (null !== $balance) {
            $roles[$balance] = Role::Balance;
        }

        if ($isConsorsbank) {
            $roles[2] = Role::Party;
        }

        $bank = match (true) {
            $isConsorsbank => 'Consorsbank',
            Role::SomeIban === ($roles[0] ?? null) && str_starts_with($rows[0][0], 'AT') => 'BAWAG / easybank',
            Role::Booking === ($roles[0] ?? null) && 6 <= $width => 'Raiffeisen ELBA',
            default => null,
        };

        return new Columns([], $roles, $isConsorsbank ? 'EUR' : null, bank: $bank);
    }

    /**
     * Which of two number columns is the running balance of the other.
     *
     * @param list<list<string>> $rows
     * @param list<int>          $columns
     */
    private static function balance(array $rows, array $columns): ?int
    {
        $amounts = new Amounts();
        foreach ($rows as $row) {
            foreach ($columns as $i) {
                $amounts->observe($row[$i]);
            }
        }
        $found = [];
        foreach ([$columns, array_reverse($columns)] as [$amount, $balance]) {
            $check = new BalanceCheck(array_map(
                static fn (array $row): array => [$amounts->parse($row[$amount]), $amounts->parse($row[$balance])],
                $rows,
            ));
            if ($check->confirmed > 0 && !$check->isInverted) {
                $found[] = $balance;
            }
        }

        return 1 === \count($found) ? $found[0] : null;
    }
}
