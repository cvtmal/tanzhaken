<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payments\Statement;

use App\Payments\Exception\UnreadableStatement;
use App\Payments\Service\Statement\ParsedStatement;
use App\Payments\Service\Statement\StatementLine;
use App\Payments\Service\Statement\StatementReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Files of banks that no code mentions: the parts of the column names and the values decide.
 */
final class CsvUnknownLayoutTest extends TestCase
{
    private const OWN = 'DE79999000101000200030';
    private const OTHER = 'DE41999000107000000011';
    private const REFERENCE = 'RF11TH000000000001 Salsa';

    /**
     * Every file has one payment of 150.00 by Vera Beispiel and one card payment of 20.00 to a shop.
     *
     * @return iterable<string, array{string, 2?: bool}>
     */
    public static function layouts(): iterable
    {
        $own = self::OWN;
        $other = self::OTHER;
        $text = self::REFERENCE;
        yield 'amounts here and abroad, three dates, a status' => [
            "Buchungsdatum,Time completed,Status,Transaktionsart,Auftraggeber/Empfänger,Counterparty IBAN,Verwendungszweck,Ursprungswährung,Ursprungsbetrag,Zahlungswährung,Zahlungsbetrag,Wallet-Saldo nach Transaktion,Wallet-IBAN,Transaktions-ID\n"
            ."05.01.2026,05.01.2026 08:15:00,Completed,Transfer,Vera Beispiel,$other,$text,EUR,150.00,EUR,150.00,1130.00,$own,T1\n"
            ."05.01.2026,N/A,Pending,Transfer,Otto Muster,$other,$text,EUR,95.00,EUR,95.00,1130.00,$own,T2\n"
            ."05.01.2026,N/A,Declined,Transfer,Otto Muster,$other,$text,EUR,95.00,EUR,95.00,1130.00,$own,T3\n"
            ."04.01.2026,04.01.2026 08:15:00,Completed,Card,Musterladen,N/A,Karte,USD,-21.50,EUR,-20.00,980.00,$own,T4\n",
        ];
        yield 'English, nothing but five columns' => [
            "Completed date,Counterparty name,Reference,Payment amount,Payment currency\n05.01.2026,Vera Beispiel,$text,150.00,EUR\n04.01.2026,Musterladen,Karte,-20.00,EUR\n",
        ];
        yield 'credit and debit under other names' => [
            "Tag der Buchung;Partnerbezeichnung;Zahlungseingang;Zahlungsausgang;Endbestand;Zahlungsgrund\n05.01.2026;Vera Beispiel;150,00;;1.130,00;$text\n04.01.2026;Musterladen;;20,00;980,00;Karte\n",
        ];
        yield 'names of columns in one word' => [
            "BookingDate;ValutaDate;BookingText;CounterpartyName;DebitAmount;CreditAmount;AccountCurrency\n05.01.2026;05.01.2026;$text;Vera Beispiel;;150.00;EUR\n04.01.2026;04.01.2026;Karte;Musterladen;20.00;;EUR\n",
        ];
        yield 'French' => [
            "Date de saisie;Nom du partenaire;Détail;Montant versé au crédit;Montant prélevé au débit;Solde du compte\n05.01.2026;Vera Beispiel;$text;150,00;;1130,00\n04.01.2026;Musterladen;Carte;;20,00;980,00\n",
        ];
        yield 'Italian, with the value date called Valuta' => [
            "Data;Descrizione della transazione;Accreditamento;Debito;Valuta;Saldo\n05.01.2026;Accredito Vera Beispiel, Musterweg 4, 9999 Musterwil, $text;150.00;;05.01.2026;1130.00\n04.01.2026;Addebito Musterladen;;20.00;04.01.2026;980.00\n",
        ];
        yield 'the counterparty is an account, the name stands elsewhere' => [
            "Date;Interest Date;Amount;Account;Counterparty;Name;Description\n2026-01-05;2026-01-05;150.00;$own;$other;Vera Beispiel;$text\n2026-01-04;2026-01-04;-20.00;$own;;Musterladen;Karte\n",
        ];
        yield 'Targobank without a header' => [
            "05.01.2026;Gutschrift   Vera Beispiel   $other   $text;;150,00;;;'$own'\n04.01.2026;Kartenzahlung   Musterladen   Karte;-20,00;;;;'$own'\n",
        ];
        yield 'Targobank without any money out' => [
            "05.01.2026;Gutschrift   Vera Beispiel   $text;;150,00;;;'$own'\n", false,
        ];
        yield 'no header, the minus sign tells the columns apart' => [
            "$own;05.01.2026;Vera Beispiel, Musterweg 4, 9999 Musterwil, $text;150,00;\n$own;04.01.2026;Musterladen;;-20,00\n",
        ];
        yield 'no header and no sign, but the balance' => [
            "05.01.2026;Vera Beispiel, Musterweg 4, 9999 Musterwil, $text;;150,00;1.180,00;EUR\n04.01.2026;Musterladen;20,00;;1.030,00;EUR\n03.01.2026;Otto Muster, Musterweg 5, 9999 Musterwil;;50,00;1.050,00;EUR\n02.01.2026;Miete;100,00;;1.000,00;EUR\n", true,
        ];
    }

    #[DataProvider('layouts')]
    public function test_a_layout_nobody_knows(string $csv, bool $hasOut = true): void
    {
        $statement = $this->read($csv);

        self::assertSame(0, $statement->unreadable);
        $line = $statement->lines[0];
        self::assertSame(['2026-01-05', 15000, 'EUR', 'Vera Beispiel'], [$line->bookedOn->format('Y-m-d'), $line->amount, $line->currency, $line->payerName]);
        self::assertStringContainsString(self::REFERENCE, $line->text);
        if ($hasOut) {
            self::assertSame(['2026-01-04', -2000], [$statement->lines[1]->bookedOn->format('Y-m-d'), $statement->lines[1]->amount]);
        } else {
            self::assertCount(1, $statement->lines);
        }
        self::assertContains($statement->accountIban, [null, self::OWN]);
        self::assertContains($line->payerIban, [null, self::OTHER]);
    }

    public function test_the_amount_in_the_currency_of_the_account_counts(): void
    {
        $statement = $this->read("Datum;Details;Währung;Betrag;Betrag in CHF\n05.01.2026;Salsa;EUR;100.00;95.00\n04.01.2026;Tango;CHF;20.00;20.00\n03.01.2026;Miete;CHF;-20.00;-20.00\n");

        self::assertSame([[9500, 'CHF'], [2000, 'CHF'], [-2000, 'CHF']], array_map(static fn (StatementLine $l): array => [$l->amount, $l->currency], $statement->lines));
    }

    // In and out of the headerless file cannot be told apart.
    #[TestWith(["05.01.2026;Vera Beispiel;;150,00;EUR\n04.01.2026;Musterladen;20,00;;EUR\n"])]
    #[TestWith(["05.01.2026;Vera Beispiel;;150,00;1.300,00;EUR\n04.01.2026;Musterladen;20,00;;980,00;EUR\n"])]
    // Lists of invoices and bookings of an accounting program are no bank statements.
    #[TestWith(["Rechnungsnummer;Kunde;Datum;Betrag;Status\n17;Vera Beispiel;05.01.2026;150,00;bezahlt\n"])]
    #[TestWith(["Datum;Belegfeld 1;Konto;Gegenkonto (ohne BU-Schlüssel);Buchungstext;Umsatz EUR\n05.01.2026;17;1200;8400;Vera Beispiel;150,00\n"])]
    // The names fit, the values do not.
    #[TestWith(["Zahlungsdatum;Zahlungsbetrag;Zahlungstext EUR\nheute;viel;Salsa\n"])]
    public function test_what_is_not_certain_is_refused(string $csv): void
    {
        $this->expectException(UnreadableStatement::class);
        $this->read($csv);
    }

    private function read(string $csv): ParsedStatement
    {
        return new StatementReader()->read($csv, 'EUR');
    }
}
