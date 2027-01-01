<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

use App\Payments\Service\Code\Iban;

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

        $pair = self::targobank($rows) ?? self::pair($rows, $width);
        $roles = [];
        $amounts = [];
        $hasText = false;
        for ($i = 0; $i < $width; ++$i) {
            $cells = array_values(array_filter(array_column($rows, $i), static fn (string $cell): bool => '' !== $cell));
            $isFull = \count($cells) === \count($rows);
            if (isset($pair[$i])) {
                $roles[$i] = $pair[$i];
                continue;
            }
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
        if (null !== $pair) {
            // Any other number is the balance, when there is one.
            if (\count($amounts) > 1) {
                return null;
            }
            $balance = $amounts[0] ?? null;
            $amounts = [];
        } elseif (2 === \count($amounts)) {
            $balance = self::balance($rows, $amounts);
            $amounts = null === $balance ? [] : array_diff($amounts, [$balance]);
        }
        // Whole numbers could be anything, unless the balance proves them.
        $isProven = null !== $pair || (1 === \count($amounts) && (null !== $balance || array_any(array_column($rows, reset($amounts)), Amounts::hasCents(...))));
        $isStatement = $isConsorsbank || array_any($roles, static fn (Role $role): bool => \in_array($role, [Role::Currency, Role::SomeIban, Role::OwnIban], true));
        if (!$isProven || !$isStatement || !$hasText || !\in_array(Role::Booking, $roles, true)) {
            return null;
        }
        if ([] !== $amounts) {
            $roles[reset($amounts)] = Role::Amount;
        }
        if (null !== $balance) {
            $roles[$balance] = Role::Balance;
        }

        if ($isConsorsbank) {
            $roles[2] = Role::Party;
        }

        $bank = match (true) {
            null !== $pair && \in_array(Role::OwnIban, $pair, true) => 'Targobank',
            $isConsorsbank => 'Consorsbank',
            Role::SomeIban === ($roles[0] ?? null) && str_starts_with($rows[0][0], 'AT') => 'BAWAG / easybank',
            Role::Booking === ($roles[0] ?? null) && 6 <= $width => 'Raiffeisen ELBA',
            default => null,
        };

        return new Columns([], $roles, $isConsorsbank ? 'EUR' : null, bank: $bank);
    }

    /**
     * Targobank: day; kind, name and purpose three blanks apart; debit; credit; ...; own account.
     *
     * @param list<list<string>> $rows
     *
     * @return array<int, Role>|null
     */
    private static function targobank(array $rows): ?array
    {
        $account = null;
        foreach ($rows[0] ?? [] as $i => $cell) {
            $account ??= $i > 3 && null !== Iban::normalise($cell) ? $i : null;
        }
        if (null === $account) {
            return null;
        }
        $spaced = 0;
        foreach ($rows as $row) {
            if ($row[$account] !== $rows[0][$account] || !Dates::looksLikeDate($row[0])
                || ('' === $row[2]) === ('' === $row[3]) || !Amounts::looksLikeAmount($row[2].$row[3]) || str_contains($row[3], '-')) {
                return null;
            }
            $spaced += (int) str_contains($row[1], '   ');
        }

        return 2 * $spaced >= \count($rows) ? [2 => Role::Debit, 3 => Role::Credit, $account => Role::OwnIban] : null;
    }

    /**
     * Two columns of which every row fills one: money out and money in. Which is which the minus signs must
     * tell, or the balance.
     *
     * @param list<list<string>> $rows
     *
     * @return array<int, Role>|null
     */
    private static function pair(array $rows, int $width): ?array
    {
        $half = $full = [];
        for ($i = 0; $i < $width; ++$i) {
            $cells = array_filter(array_column($rows, $i), static fn (string $cell): bool => '' !== $cell);
            if ([] !== $cells && array_all($cells, Amounts::looksLikeAmount(...)) && !array_all($cells, Dates::looksLikeDate(...)) && array_any($cells, Amounts::hasCents(...))) {
                if (\count($cells) === \count($rows)) {
                    $full[] = $i;
                } else {
                    $half[] = $i;
                }
            }
        }
        if (2 !== \count($half) || \count($full) > 1 || array_any($rows, static fn (array $row): bool => ('' === $row[$half[0]]) === ('' === $row[$half[1]]))) {
            return null;
        }
        $isOut = static fn (int $i, bool $expected): bool => array_all($rows, static fn (array $row): bool => '' === $row[$i] || $expected === (1 === preg_match('/^\D*[-\x{2212}]/u', $row[$i])));
        foreach ([$half, array_reverse($half)] as [$debit, $credit]) {
            if ($isOut($debit, true) && $isOut($credit, false)) {
                return [$debit => Role::Debit, $credit => Role::Credit];
            }
        }
        if ([] === $full || !$isOut($half[0], false) || !$isOut($half[1], false)) {
            return null;
        }
        // One of both as money out: the balance confirms it, or contradicts it.
        foreach ([$half, array_reverse($half)] as [$debit, $credit]) {
            $signed = array_map(static fn (array $row): array => ['' === $row[$debit] ? $row[$credit] : '-'.$row[$debit], $row[$full[0]]], $rows);
            if (1 === self::balance($signed, [0, 1]) && self::isSigned($signed)) {
                return [$debit => Role::Debit, $credit => Role::Credit];
            }
        }

        return null;
    }

    /**
     * Whether the balances confirm these signs more than once, with money in both directions.
     *
     * @param list<list<string>> $signed amount and balance
     */
    private static function isSigned(array $signed): bool
    {
        $amounts = new Amounts();
        foreach ($signed as [$amount, $balance]) {
            $amounts->observe($amount);
            $amounts->observe($balance);
        }
        $check = new BalanceCheck(array_map(static fn (array $row): array => [$amounts->parse($row[0]), $amounts->parse($row[1])], $signed));

        return $check->confirmed > 1 && 2 * $check->confirmed >= \count($signed) && [] === $check->contradicted;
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
