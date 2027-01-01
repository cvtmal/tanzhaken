<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

use App\Payments\Service\Code\Iban;

/**
 * Corrects what the name of a column promises by what stands in it: "Counterparty" can be a name or an account.
 */
final class ColumnCheck
{
    private const ACCOUNT_OF = [
        Role::Party->name => Role::PartyIban,
        Role::Payer->name => Role::PayerIban,
        Role::Payee->name => Role::PayeeIban,
    ];

    /**
     * @param list<list<string>> $rows some rows below the header
     */
    public static function apply(Columns $columns, array $rows): Columns
    {
        $roles = [];
        foreach ($columns->roles as $i => $role) {
            $account = self::ACCOUNT_OF[$role->name] ?? null;
            $person = array_find_key(self::ACCOUNT_OF, static fn (Role $r): bool => $r === $role);
            if (null === $account && null === $person) {
                continue;
            }
            $cells = array_values(array_filter(array_column($rows, $i), static fn (string $cell): bool => '' !== $cell));
            if ([] === $cells) {
                continue;
            }
            if (null !== $account && array_all($cells, static fn (string $cell): bool => null !== Iban::normalise($cell))) {
                $roles[$i] = $account;
            } elseif (null !== $person && \count(array_unique($cells)) > 1 && !array_any($cells, static fn (string $cell): bool => 1 === preg_match('/\d{3}/', $cell))) {
                $roles[$i] = \constant(Role::class.'::'.$person);
            }
        }

        return [] === $roles ? $columns : $columns->with($roles);
    }
}
