<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

use App\Payments\Exception\UnreadableStatement;
use App\Payments\Service\Statement\StateText;

/**
 * Which column to read for what, decided from the header and from the values of all rows.
 */
final readonly class Layout
{
    /**
     * @param list<int>                $dates             every date column
     * @param list<int>                $orderDates        of the order, not of the booking
     * @param array<int, int>          $currencies        the currency column of every money column
     * @param list<int>                $amounts           columns with one signed amount
     * @param list<int>                $credits
     * @param list<int>                $debits
     * @param list<int>                $parties
     * @param list<int>                $payers
     * @param list<int>                $payees
     * @param list<int>                $partyIbans
     * @param list<int>                $payerIbans
     * @param list<int>                $payeeIbans
     * @param list<int>                $ownIbans
     * @param string|null              $ownOfPairs        the account in every pair of payer and payee
     * @param list<int>                $kinds
     * @param list<int>                $categories
     * @param list<int>                $texts             in file order, kinds and categories included
     * @param array<int, bool>         $flags             columns named after a state, as "pending" or "booked": what a yes in them says about being booked
     * @param array<int, list<string>> $marks             values that set some rows apart, and nothing says why
     * @param int                      $width             cells further right belong to no column
     * @param array<int, string>       $headerCurrencies
     * @param bool                     $isUnsigned        nothing in the table says which bookings are money out
     * @param bool                     $isBankKnown       by its header: then the amounts have a sign when they need one
     * @param bool|null                $debitsAreNegative null when the debit column mixes signs without a majority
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
        public array $headerCurrencies,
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
        public array $flags,
        public array $marks,
        public int $width,
        public bool $isSigned,
        public bool $isUnsigned,
        public bool $isBankKnown,
        public ?bool $debitsAreNegative,
    ) {
    }

    public static function resolve(Columns $columns, Profile $profile): self
    {
        $flags = self::flags($columns, $profile);
        $status = $columns->all(Role::Status);
        $columns = $columns->with(self::corrections($columns, $profile));
        $columns = $columns->with(array_map(static fn (): Role => Role::Ignored, $flags));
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
        $headerCurrencies = array_filter(array_map(static fn (int $i): ?string => Currency::find($columns->headers[$i] ?? ''), array_combine($money, $money)));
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
        $marks = [];
        foreach ($texts as $i) {
            $rare = $profile->rareValues($i);
            $isStatus = \in_array($i, $status, true) || ('' === ($columns->headers[$i] ?? null) && $profile->isUsuallyFilled($i));
            $isMark = $isStatus ? static fn (string $value): bool => null === StateText::isBooked($value) : self::isMark(...);
            // More letters than that are a code of the bank.
            if ([] !== $rare && (\count($rare) < 3 || $isStatus) && array_all($profile->values($i) ?? [], $isMark)) {
                $marks[$i] = $rare;
            }
        }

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
            $headerCurrencies,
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
            $flags,
            $marks,
            max(\count($columns->headers), $width),
            $negatives > 0,
            0 === $negatives && null === $direction && [] !== $amounts && [] === $credits,
            null !== BankName::guess($columns, []),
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
            if (null === $values || !array_any($values, static fn (string $v): bool => null !== StateText::isBooked($v))) {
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

    /**
     * "Vorgemerkt" or "Gebucht" as the name of a column with yes and no, a cross, or the day it happened.
     *
     * @return array<int, bool>
     */
    private static function flags(Columns $columns, Profile $profile): array
    {
        $flags = [];
        foreach ($columns->headers as $i => $header) {
            $name = (string) preg_replace('/ (?:am|on|at|le|il|in|betrag|amount|montant|importo|chf|eur)$/i', '', $header);
            $isBooked = StateText::isOpen($name) ? false : StateText::isBooked($name);
            $isDate = ($profile->dated[$i] ?? 0) > 0;
            // A day in every row is no exception: "created on".
            if (StateText::isReasonColumn($header)) {
                $flags[$i] = false;
                continue;
            }
            if (null === $isBooked || ($isDate && ($isBooked || $profile->dated[$i] >= $profile->rows)) || \in_array(HeaderWords::role($header), [Role::Amount, Role::Credit, Role::Debit], true)) {
                continue;
            }
            $values = $profile->values($i);
            if (null !== $values ? array_all($values, static fn (string $value): bool => null !== Words::isYes($value)) : $isDate) {
                $flags[$i] = $isBooked;
            }
        }

        return $flags;
    }

    /**
     * A sign or a single letter.
     */
    private static function isMark(string $value): bool
    {
        return 1 === preg_match('/^(?:[^\p{L}\p{N}\s]{1,3}|[(\[]?\p{L}{1,2}[)\]]|\p{L}\.?)$/uD', $value);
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
