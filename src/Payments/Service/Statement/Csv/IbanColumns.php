<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

use App\Payments\Service\Code\Iban;

/**
 * Whose IBANs stand in which column, learned from all bookings of a table. An IBAN taken for the
 * account of the statement by mistake would be a customer's, so only what every row confirms counts.
 */
final class IbanColumns
{
    private const MANY = 4;
    private const NAMED = [Role::PartyIban, Role::PayerIban, Role::PayeeIban];

    /** @var array<int, Role> the columns that hold IBANs by their header */
    private readonly array $roles;

    private int $rows = 0;

    /** @var array<int, int> rows with an IBAN, by column */
    private array $filled = [];

    /** @var array<int, string|false> the only IBAN of a column, false when there are several */
    private array $only = [];

    /** @var array<string, true> IBANs in columns whose header we do not know, two are enough */
    private array $unnamed = [];

    /** @var array<string, true>|null IBANs that took part in every booking between two accounts */
    private ?array $always = null;

    /** @var array<string, array{int, int, int}> by IBAN: on our side when money came in, when it went out, and on the other side */
    private array $sides = [];

    /** @var array<string, true> names of other parties, a few are enough */
    private array $names = [];

    public function __construct(private readonly Columns $columns)
    {
        $this->roles = array_filter(
            $columns->roles,
            static fn (Role $role): bool => Role::SomeIban === $role || \in_array($role, self::NAMED, true),
        );
    }

    /**
     * @param list<string> $row
     */
    public function observe(array $row, bool $isMoneyOut): void
    {
        ++$this->rows;
        $payer = $payee = null;
        foreach ($this->roles as $i => $role) {
            $iban = Iban::normalise($row[$i] ?? '');
            if (null === $iban) {
                continue;
            }
            $this->filled[$i] = ($this->filled[$i] ?? 0) + 1;
            $this->only[$i] = \in_array($this->only[$i] ?? $iban, [$iban], true) ? $iban : false;
            if (Role::PayerIban === $role) {
                $payer ??= $iban;
            } elseif (Role::PayeeIban === $role) {
                $payee ??= $iban;
            }
        }
        foreach ($row as $i => $cell) {
            if ('' !== $cell && \count($this->names) < self::MANY && \in_array($this->columns->roles[$i] ?? null, [Role::Party, Role::Payer, Role::Payee], true)) {
                $this->names[mb_strtolower($cell)] = true;
            }
            if (\count($this->unnamed) < 2 && !isset($this->columns->roles[$i]) && preg_match('/^[A-Z]{2}\d{2}/', $cell)) {
                $iban = Iban::normalise($cell);
                if (null !== $iban) {
                    $this->unnamed[$iban] = true;
                }
            }
        }
        if (null === $payer || null === $payee || $payer === $payee) {
            return;
        }

        $both = [$payer => true, $payee => true];
        $this->always = null === $this->always ? $both : array_intersect_key($this->always, $both);
        [$own, $other] = $isMoneyOut ? [$payer, $payee] : [$payee, $payer];
        [$in, $out, $opposite] = $this->sides[$own] ?? [0, 0, 0];
        $this->sides[$own] = $isMoneyOut ? [$in, $out + 1, $opposite] : [$in + 1, $out, $opposite];
        [$in, $out, $opposite] = $this->sides[$other] ?? [0, 0, 0];
        $this->sides[$other] = [$in, $out, $opposite + 1];
    }

    /**
     * The one account that is payer or payee of every booking, on the side its sign tells for most. When
     * all bookings are between the same two, only money in both directions tells which is ours: some banks
     * keep the roles of the original payment when it is returned.
     */
    public function ownOfPairs(): ?string
    {
        $found = [];
        foreach (array_map(strval(...), array_keys($this->always ?? [])) as $iban) {
            [$in, $out, $opposite] = $this->sides[$iban];
            if (1 === \count($this->always ?? []) ? $in + $out > $opposite : $in > 0 && $out > 0 && 0 === $opposite) {
                $found[] = $iban;
            }
        }

        return 1 === \count($found) ? $found[0] : null;
    }

    /**
     * What the columns that do not say whose accounts they hold really are.
     *
     * @param bool $isBankKnown the header is that of a bank that puts its customer's account left of the date
     *
     * @return array<int, Role>
     */
    public function corrections(int $firstDate, bool $isBankKnown): array
    {
        $roles = [];
        foreach ($this->roles as $i => $role) {
            $key = CsvText::key($this->columns->headers[$i] ?? '');
            // Bank Austria calls the payer's account so, next to the payee's; others their customer's.
            $isCustomers = 'auftraggeberkonto' === $key && !$this->columns->has(Role::PayeeIban);
            if (Role::SomeIban === $role || $isCustomers) {
                $roles[$i] = $this->resolve($i, $firstDate, $isBankKnown, 'konto' === $key, $isCustomers);
            }
        }

        return $roles;
    }

    private function resolve(int $column, int $firstDate, bool $isBankKnown, bool $isKonto, bool $isCustomers): Role
    {
        $isLeft = $column < $firstDate;
        if (0 === ($this->filled[$column] ?? 0)) {
            // Account numbers only: nothing to compare payments by.
            return $isLeft || $isCustomers ? Role::OwnIban : ($isKonto ? Role::Text : Role::PartyIban);
        }
        if ($this->columns->has(Role::OwnIban)) {
            return Role::PartyIban;
        }
        if ($isLeft && $isBankKnown) {
            return Role::OwnIban;
        }
        if (!$isBankKnown && \is_string($this->only[$column]) && $this->filled[$column] === $this->rows && \count($this->names) >= self::MANY) {
            // So many people do not share one account.
            return Role::OwnIban;
        }
        $hasOther = $this->hasOther($column);
        $names = $this->columns->all(Role::Party, Role::Payer, Role::Payee);
        if (!$hasOther && !$isKonto && ([] !== $names && !$isLeft || \in_array($column - 1, $names, true))) {
            // The only account next to the name of the other party, or after it, is theirs.
            return Role::PartyIban;
        }
        if (\is_string($this->only[$column]) && $this->filled[$column] === $this->rows) {
            // The same IBAN everywhere is the customer's when another column has the other parties'.
            // Alone, it may be that of the only payer: then it is nobody's.
            return $hasOther ? Role::OwnIban : Role::Text;
        }

        return $hasOther || $isKonto ? Role::Text : Role::PartyIban;
    }

    /**
     * Another column that says it holds the other party's account, or holds different ones.
     */
    private function hasOther(int $column): bool
    {
        return [] !== array_diff_key($this->unnamed, [(string) $this->only[$column] => true]) || array_any(
            $this->roles,
            fn (Role $role, int $i): bool => $i !== $column && (Role::SomeIban !== $role || false === ($this->only[$i] ?? null)),
        );
    }
}
