<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

use App\Payments\Service\Statement\StateText;

/**
 * The columns of a table: what the header says each one holds.
 */
final readonly class Columns
{
    /**
     * @param array<int, string> $headers    empty strings when the file has no header row
     * @param array<int, Role>   $roles      only the columns whose role is known
     * @param string|null        $currency   of a bank that keeps accounts in one currency and never prints it
     * @param string|null        $bank       when the file has no header to know it by
     * @param bool               $isDayFirst the bank is known to write 31/12/2026
     */
    public function __construct(
        public array $headers,
        public array $roles,
        public ?string $currency = null,
        public bool $isDayFirst = false,
        public ?string $bank = null,
    ) {
    }

    /**
     * Null when the row is not a header we can use: it must name a date and an amount.
     *
     * @param list<string> $row
     * @param bool         $isGuessing also take names that no bank we know uses
     */
    public static function fromHeader(array $row, bool $isGuessing = false): ?self
    {
        if (\count($row) < 3) {
            return null;
        }
        $roles = [];
        $names = 0;
        foreach ($row as $i => $cell) {
            if ('' === $cell) {
                continue;
            }
            if (\strlen($cell) > 80 || Dates::looksLikeDate($cell) || Amounts::looksLikeAmount($cell)) {
                return null;
            }
            ++$names;
            $role = HeaderWords::role($cell) ?? ($isGuessing ? HeaderGuess::role($cell) : null);
            if (null !== $role) {
                $isMoneyOrDay = \in_array($role, [Role::Amount, Role::Credit, Role::Debit, Role::Booking, Role::Date, Role::Value], true);
                $roles[$i] = $isMoneyOrDay && (StateText::isOpenColumn($cell) || preg_match('/(?<!\pL)(?:rappen|cents|centimes|TCHF|TEUR|tausend)(?!\pL)/iu', $cell)) ? Role::Ignored : $role;
            }
        }
        // Swiss banks that keep these accounts in francs only and never say so.
        $isNeon = self::names($row, 'Date', 'Amount', 'Original currency', 'Description', 'Subject', 'Spaces');
        $isBekb = self::names($row, 'Zusatzinfos Buchung', 'Name Auftraggeber / Begünstigter', 'Zusatzinfos Transaktion');
        $isYuh = self::names($row, 'DATE', 'ACTIVITY TYPE', 'ACTIVITY NAME', 'DEBIT CURRENCY', 'CREDIT CURRENCY');
        if ($isNeon) {
            $roles[(int) array_search('Description', $row, true)] = Role::Party;
        }
        $columns = new self($row, $roles, $isNeon || $isBekb ? 'CHF' : null, $isYuh);
        $isHeader = \count($roles) >= 3 && 3 * \count($roles) >= $names
            && [] !== $columns->all(Role::Booking, Role::Date, Role::Value, Role::Trade)
            && [] !== $columns->all(Role::Amount, Role::Credit, Role::Debit, Role::Direction)
            && ($columns->has(Role::Balance) || !HeaderGuess::isBookkeeping($row));

        return $isHeader ? $columns : null;
    }

    /**
     * @return list<int> in the order of the roles, then of the columns
     */
    public function all(Role ...$roles): array
    {
        $found = [];
        foreach ($roles as $role) {
            array_push($found, ...array_keys($this->roles, $role, true));
        }

        return $found;
    }

    public function has(Role $role): bool
    {
        return \in_array($role, $this->roles, true);
    }

    /**
     * @param array<int, Role> $roles
     */
    public function with(array $roles): self
    {
        return new self($this->headers, array_replace($this->roles, $roles), $this->currency, $this->isDayFirst, $this->bank);
    }

    /**
     * @param list<string> $row
     */
    private static function names(array $row, string ...$headers): bool
    {
        return [] === array_diff($headers, $row);
    }
}
