<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

use App\Payments\Exception\UnreadableStatement;

/**
 * Which column to read for what, decided from the header and from the values of all rows.
 */
final readonly class Layout
{
    /**
     * @param list<int>       $dates             every date column
     * @param list<int>       $orderDates        of the order, not of the booking
     * @param array<int, int> $currencies        the currency column of every money column
     * @param list<int>       $amounts           columns with one signed amount
     * @param list<int>       $credits
     * @param list<int>       $debits
     * @param list<int>       $parties
     * @param list<int>       $payers
     * @param list<int>       $payees
     * @param list<int>       $partyIbans
     * @param list<int>       $payerIbans
     * @param list<int>       $payeeIbans
     * @param list<int>       $ownIbans
     * @param string|null     $ownOfPairs        the account in every pair of payer and payee
     * @param list<int>       $kinds
     * @param list<int>       $categories
     * @param list<int>       $texts             in file order, kinds and categories included
     * @param int             $width             cells further right belong to no column
     * @param bool            $isUnsigned        nothing in the table says which bookings are money out
     * @param bool|null       $debitsAreNegative null when the debit column mixes signs without a majority
     */
    private function __construct(
        public ?int $date,
        public array $dates,
        public array $orderDates,
        public array $amounts,
        public array $credits,
        public array $debits,
        public ?int $direction,
        public ?int $detail,
        public ?int $balance,
        public array $currencies,
        public ?string $headerCurrency,
        public ?string $balanceCurrency,
        public ?int $valueDate,
        public ?int $status,
        public ?int $bankReference,
        public array $parties,
        public array $payers,
        public array $payees,
        public array $partyIbans,
        public array $payerIbans,
        public array $payeeIbans,
        public array $ownIbans,
        public ?string $ownOfPairs,
        public array $kinds,
        public array $categories,
        public array $texts,
        public int $width,
        public bool $isSigned,
        public bool $isUnsigned,
        public ?bool $debitsAreNegative,
    ) {
    }

    public static function resolve(Columns $columns, Profile $profile): self
    {
        $columns = $columns->with(self::corrections($columns, $profile));
        $amounts = $columns->all(Role::Amount);
        $credits = $columns->all(Role::Credit);
        $debits = $columns->all(Role::Debit);
        if ([] === $credits || [] === $debits) {
            // Half a pair next to a signed amount column adds nothing and its sign is unknown.
            if ([] !== $amounts) {
                $credits = $debits = [];
            }
        }

        $negatives = 0;
        foreach ($amounts as $i) {
            $negatives += $profile->negatives($i);
        }
        $direction = self::direction($columns, $profile, 0 === $negatives && [] === $credits && [] === $debits);

        $money = [...$amounts, ...$credits, ...$debits];
        $headerCurrency = null;
        foreach ($money as $i) {
            $headerCurrency ??= Currency::find($columns->headers[$i] ?? '');
        }
        $balance = $columns->all(Role::Balance)[0] ?? null;

        $width = $profile->usualWidth();
        if ($columns->has(Role::Credit) && $columns->has(Role::Debit) && [] !== $columns->headers && $width > \count($columns->headers)) {
            // The names no longer stand above their columns: credit and debit could be swapped.
            throw new UnreadableStatement(UnreadableStatement::UNKNOWN_FORMAT, 'fewer names than columns');
        }
        $known = array_keys($columns->roles);
        $texts = $columns->all(Role::Text, Role::Type, Role::Category);
        $count = max(\count($columns->headers), $width);
        for ($i = 0; $i < $count; ++$i) {
            if (!\in_array($i, $known, true) && $i !== $direction) {
                $texts[] = $i;
            }
        }
        sort($texts);

        $negativeDebits = $positiveDebits = 0;
        foreach ($debits as $i) {
            $negativeDebits += $profile->negatives($i);
            $positiveDebits += $profile->positives($i);
        }

        return new self(
            self::date($columns, $profile),
            $columns->all(Role::Booking, Role::Date, Role::Value, Role::Trade),
            $columns->all(Role::Trade),
            $amounts,
            $credits,
            $debits,
            $direction,
            $columns->all(Role::Detail)[0] ?? null,
            $balance,
            self::currencies($columns, [...$money, ...$columns->all(Role::Detail)]),
            $headerCurrency,
            null === $balance ? null : Currency::find($columns->headers[$balance] ?? ''),
            array_find($columns->all(Role::Value), static fn (int $i): bool => 2 * $profile->dated[$i] >= $profile->rows),
            $columns->all(Role::Status)[0] ?? null,
            $columns->all(Role::BankReference)[0] ?? null,
            $columns->all(Role::Party),
            $columns->all(Role::Payer),
            $columns->all(Role::Payee),
            $columns->all(Role::PartyIban),
            $columns->all(Role::PayerIban),
            $columns->all(Role::PayeeIban),
            $columns->all(Role::OwnIban),
            $columns->has(Role::OwnIban) ? null : $profile->ibans->ownOfPairs(),
            $columns->all(Role::Type),
            $columns->all(Role::Category),
            $texts,
            max(\count($columns->headers), $width),
            $negatives > 0,
            0 === $negatives && null === $direction && [] !== $amounts && [] === $credits,
            $negativeDebits === $positiveDebits && $negativeDebits > 0 ? null : $negativeDebits > $positiveDebits,
        );
    }

    /**
     * Roles that only the whole header or the values can tell.
     *
     * @return array<int, Role>
     */
    private static function corrections(Columns $columns, Profile $profile): array
    {
        $roles = [];
        $firstDate = min([\PHP_INT_MAX, ...$columns->all(Role::Booking, Role::Date, Role::Value, Role::Trade)]);

        // "Valuta" is a date in German and Italian, and some banks use it for the currency.
        foreach ($columns->all(Role::Value) as $i) {
            $values = $profile->values($i);
            if (null !== $values && array_all($values, Currency::isCode(...))) {
                $roles[$i] = Role::Currency;
            }
        }
        // "Gutschrift / Belastung" may be words next to the real amount.
        $amounts = $columns->all(Role::Amount);
        foreach ($amounts as $i) {
            if (\count($amounts) > 1 && 0 === $profile->negatives($i) + $profile->positives($i)) {
                $values = $profile->values($i);
                $roles[$i] = null !== $values && self::areDirections($values) ? Role::Direction : Role::Text;
            }
        }
        // "Betrag" abroad and "Betrag in CHF": the second moved the account.
        $stated = array_values(array_filter($amounts, static fn (int $i): bool => null !== Currency::find($columns->headers[$i] ?? '')));
        if (1 !== \count($stated)) {
            $stated = array_values(array_filter($amounts, static fn (int $i): bool => null !== HeaderWords::role($columns->headers[$i] ?? '')));
        }
        if ($profile->hasTwoAmounts && 1 === \count($stated)) {
            foreach (array_diff($amounts, $stated) as $i) {
                $roles[$i] ??= Role::Ignored;
            }
        }
        // A number that several bookings share is not that of a booking.
        foreach ($columns->all(Role::BankReference) as $n => $i) {
            if ($n > 0) {
                $roles[$i] = Role::Text;
            } elseif (null !== ($values = $profile->values($i)) && $profile->rows > 3 * \count($values)) {
                $roles[$i] = Role::Text;
            }
        }
        // "Name" next to "Recipient" is the one who paid.
        if (1 === \count($columns->all(Role::Party)) && 'name' === CsvText::key($columns->headers[$columns->all(Role::Party)[0]] ?? '') && !$columns->has(Role::Payer) && $columns->has(Role::Payee)) {
            $roles[$columns->all(Role::Party)[0]] = Role::Payer;
        }
        // N26 calls the other party "payee" also when it paid.
        if (!$columns->has(Role::Party) && !$columns->has(Role::Payer)) {
            foreach ($columns->all(Role::Payee) as $i) {
                $roles[$i] = Role::Party;
            }
        }
        // UBS repeats the name of the account next to three numbered
        // descriptions, which are the kind of booking, the other party and the purpose.
        $keys = array_map(CsvText::key(...), $columns->headers);
        if (\in_array('beschreibung1', $keys, true) && false !== $i = array_search('beschreibung', $keys, true)) {
            $roles[$i] = Role::Ignored;
            $roles[(int) array_search('beschreibung1', $keys, true)] = Role::Type;
            if (false !== $party = array_search('beschreibung2', $keys, true)) {
                $roles[$party] = Role::Party;
            }
        }
        // "Soll/Haben" may be a letter or the signed amount itself.
        foreach ($columns->all(Role::Direction) as $i) {
            if (!$columns->has(Role::Amount) && $profile->negatives($i) + $profile->positives($i) > 0) {
                $roles[$i] = Role::Amount;
            } elseif (Role::Direction === ($roles[$i] ?? Role::Direction) && null !== ($values = $profile->values($i)) && !self::areDirections($values)) {
                $roles[$i] = Role::Text;
            }
        }
        $isBankKnown = null !== BankName::guess($columns, []);
        $roles = $profile->ibans->corrections($firstDate, $isBankKnown) + $roles;
        // With two booking dates, that of the operation is the day of the order (UBS in French and Italian).
        $bookings = $columns->all(Role::Booking);
        foreach ($bookings as $i) {
            if (\count($bookings) > 1 && preg_match('/^(data|date)(dell|del|de|d)?l?operazion|^(data|date)(del|d)?operation/', CsvText::key($columns->headers[$i] ?? ''))) {
                $roles[$i] = Role::Trade;
            }
        }
        // Volksbanken name the account holder first, then the other party.
        $names = [];
        foreach ($columns->all(Role::Party) as $i) {
            $names[CsvText::key($columns->headers[$i] ?? '')] = $i;
        }
        if (isset($names['empfangerzahlungspflichtiger'], $names['auftraggeberzahlungsempfanger'])) {
            $roles[$names['auftraggeberzahlungsempfanger']] = Role::Ignored;
        }
        // "Status" or "Info" can be anything.
        foreach ($columns->all(Role::Status) as $i) {
            $values = $profile->values($i);
            if (null === $values || !array_any($values, static fn (string $v): bool => null !== Words::isBooked($v))) {
                $roles[$i] = Role::Text;
            }
        }
        foreach ($columns->all(Role::Balance) as $n => $i) {
            if ($n > 0) {
                $roles[$i] = Role::Ignored;
            }
        }

        return $roles;
    }

    private static function direction(Columns $columns, Profile $profile, bool $isNeeded): ?int
    {
        $candidates = $columns->all(Role::Direction);
        foreach ($columns->headers as $i => $header) {
            if (!isset($columns->roles[$i]) && '' === CsvText::key($header)) {
                $candidates[] = $i;
            }
        }
        for ($i = \count($columns->headers); $i < $profile->usualWidth(); ++$i) {
            $candidates[] = $i;
        }
        if ($isNeeded) {
            foreach ($columns->headers as $i => $header) {
                if (!\in_array($i, $candidates, true) && \in_array($columns->roles[$i] ?? null, [Role::Type, Role::Text, null], true)) {
                    $candidates[] = $i;
                }
            }
        }
        foreach ($candidates as $i) {
            $values = $profile->values($i);
            if (null !== $values && self::areDirections($values)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param list<string> $values
     */
    private static function areDirections(array $values): bool
    {
        return array_all($values, static fn (string $value): bool => null !== Words::direction($value));
    }

    /**
     * The booking date. Another date may stand in only when the bank writes the booking date in a way
     * nobody can read, never when it is empty or says "pending"; the day of the order only when there
     * is no other date at all.
     */
    private static function date(Columns $columns, Profile $profile): ?int
    {
        $candidates = $columns->all(Role::Booking, Role::Date, Role::Value);
        foreach ([] === $candidates ? $columns->all(Role::Trade) : $candidates as $i) {
            if ($profile->dated[$i] >= $profile->undated[$i]) {
                return $i;
            }
        }

        return null;
    }

    /**
     * With several currency columns the nearest one belongs to an amount, better right of it than left.
     *
     * @param list<int> $money
     *
     * @return array<int, int>
     */
    private static function currencies(Columns $columns, array $money): array
    {
        $found = [];
        foreach ($money as $amount) {
            $candidates = $columns->all(Role::Currency);
            usort($candidates, static fn (int $a, int $b): int => abs($a - $amount) <=> abs($b - $amount) ?: $b <=> $a);
            if ([] !== $candidates) {
                $found[$amount] = $candidates[0];
            }
        }

        return $found;
    }
}
