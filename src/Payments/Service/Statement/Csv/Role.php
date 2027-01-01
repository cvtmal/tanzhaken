<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

/**
 * What a column of a bank's CSV file holds.
 */
enum Role
{
    case Booking;
    /** A date column that is just called "date". */
    case Date;
    case Value;
    /** When the card was used or the order given: only when the file has no better date. */
    case Trade;
    /** One signed amount. */
    case Amount;
    case Credit;
    case Debit;
    /** The amount of one payment inside a batch booking. */
    case Detail;
    /** Soll or Haben, D or C, + or -. */
    case Direction;
    case Currency;
    case Balance;
    /** The other party, whichever way the money went. */
    case Party;
    case Payer;
    case Payee;
    case PartyIban;
    case PayerIban;
    case PayeeIban;
    /** An IBAN or account number of whom, the header does not say. */
    case SomeIban;
    case OwnIban;
    case BankReference;
    case Status;
    /** The kind of booking; also a text. */
    case Type;
    case Text;
    /** How the bank or the owner sorts the booking: "Income", "Salary". Nobody who paid wrote it. */
    case Category;
    /** Says nothing about the single payment, or repeats it in another currency. */
    case Ignored;
}
