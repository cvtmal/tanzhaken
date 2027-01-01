<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payments\Statement;

use App\Payments\Exception\UnreadableStatement;
use App\Payments\Service\Statement\ParsedStatement;
use App\Payments\Service\Statement\StatementLine;
use App\Payments\Service\Statement\StatementReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ways of banks to list money that is not there: left out, or marked so that the teacher is asked.
 */
final class CsvDoubtTest extends TestCase
{
    private const HEADER = "Datum;Name;Zahlungszweck;Betrag CHF\n";
    private const BOOKED = "09.03.2026;Vera Beispiel;Salsa;180.00\n05.03.2026;Musterladen;Einkauf;-20.00\n04.03.2026;Eva Beispiel;Tango;180.00\n";
    private const OPEN = "10.03.2026;Otto Muster;Salsa;180.00\n";

    /**
     * Every file has booked payments by Vera and Eva, and one by Otto that is not there.
     *
     * @return iterable<string, array{string}>
     */
    public static function files(): iterable
    {
        $marked = static fn (string $name, string $open, string $booked = ''): string => str_replace("\n", ";$name\n", self::HEADER).str_replace("\n", ";$open\n", self::OPEN).str_replace("\n", ";$booked\n", self::BOOKED);
        foreach (['vorgem.', 'wird verarbeitet', 'Rejected (AC04)', 'à venir', 'annullata', 'Entwurf', '*', 'P', 'nein'] as $state) {
            yield "status $state" => [$marked('Status', $state)];
        }
        foreach (['abgelehnt', 'in sospeso', '(v)', '!'] as $state) {
            yield "column without a name, $state" => [$marked('', $state)];
        }
        yield 'another letter than most' => [$marked('Art', 'V', 'G')];
        foreach (['wartend' => 'ok', 'hängig' => 'verarbeitet', '20' => '10'] as $open => $booked) {
            yield "status $open, others $booked" => [$marked('Zustand', (string) $open, $booked)];
        }
        yield 'why it failed' => [$marked('Rückgabegrund', 'MD06')];
        yield 'an expected amount beside the others' => ["Datum;Name;Zahlungszweck;Betrag CHF;Betrag (vorgemerkt)\n10.03.2026;Otto Muster;Salsa;;180.00\n".str_replace("\n", ";\n", self::BOOKED)];
        yield 'named pending, yes and no' => [$marked('Vorgemerkt', 'ja', 'nein')];
        yield 'named cancelled, a cross' => [$marked('Storniert', 'x')];
        yield 'named refunded, an amount' => [$marked('Refunded', '180.00', '0.00')];
        yield 'named booked, a tick for the others' => [$marked('Gebucht', '', '✓')];
        yield 'in the text' => [self::HEADER.str_replace('Salsa', 'Salsa (offen)', self::OPEN).self::BOOKED];
        yield 'in the line below' => [self::HEADER.self::BOOKED.self::OPEN.";;Storniert am 11.03.2026;\n"];

        foreach (['Vorgemerkte Umsätze', 'Pending transactions', 'Opérations en cours', 'Movimenti in attesa', 'Daueraufträge', 'Noch nicht gebuchte Umsätze'] as $title) {
            yield "title $title, then booked ones" => ["$title\n".self::HEADER.self::OPEN."\nGebuchte Umsätze\n".self::HEADER.self::BOOKED];
            yield "title $title, in the table" => [self::HEADER.self::BOOKED."$title;;;\n".self::OPEN];
        }
        yield 'title with the sum beside it' => [self::HEADER.self::BOOKED."Vorgemerkte Umsätze;;;180.00\n".self::OPEN];
        yield 'a second table without the balance' => ["Datum;Name;Zahlungszweck;Betrag CHF;Saldo\n09.03.2026;Vera Beispiel;Salsa;180.00;1340.00\n05.03.2026;Musterladen;Einkauf;-20.00;1160.00\n04.03.2026;Eva Beispiel;Tango;180.00;1180.00\n\n".self::HEADER.self::OPEN."10.03.2026;Musterladen;Einkauf;-20.00\n"];
        yield 'a second table, and nothing says which is which' => ["Vorgemerkte Umsätze\n".self::HEADER.self::OPEN.self::HEADER.self::OPEN."Umsätze\n".self::HEADER.self::BOOKED];
        yield 'a note explains the sign' => ["* = vorgemerkt\n\n".self::HEADER.str_replace('Otto', '* Otto', self::OPEN).self::BOOKED];

        $balances = "Datum;Name;Zahlungszweck;Betrag CHF;Saldo CHF\n%s09.03.2026;Vera Beispiel;Salsa;180.00;1340.00\n05.03.2026;Musterladen;Einkauf;-20.00;1160.00\n04.03.2026;Eva Beispiel;Tango;180.00;1180.00\n";
        foreach (['empty' => '', 'unchanged' => '1340.00', 'zero' => '0.00'] as $name => $balance) {
            yield "balance $name" => [\sprintf($balances, "10.03.2026;Otto Muster;Salsa;180.00;$balance\n")];
        }
        yield 'balance at the end of the day in every row' => [\sprintf($balances, "10.03.2026;Otto Muster;Salsa;180.00;1320.00\n10.03.2026;Musterladen;Einkauf;-20.00;1320.00\n")];

        $days = "Datum;Valuta;Name;Zahlungszweck;Betrag CHF\n10.03.2026;%s;Otto Muster;Salsa;180.00\n".str_replace(['09.03.2026', '05.03.2026', '04.03.2026'], ['09.03.2026;09.03.2026', '05.03.2026;05.03.2026', '04.03.2026;04.03.2026'], self::BOOKED);
        foreach (['empty' => '', 'a word' => 'folgt', 'far away' => '30.06.2026', 'impossible' => '31.12.9999'] as $name => $day) {
            yield "value date $name" => [\sprintf($days, $day)];
        }

        yield 'an order in parts without a sign' => [self::HEADER."10.03.2026;;Sammelauftrag;-360.00\n".self::OPEN."10.03.2026;Ina Muster;Salsa;180.00\n".self::BOOKED];
        yield 'total of a person' => [self::HEADER."10.03.2026;Total Otto Muster;;180.00\n".self::BOOKED];
        yield 'cut in the last amount' => [self::HEADER.self::BOOKED.'03.03.2026;Otto Muster;Salsa;180'];
        yield 'amount abroad only' => ["Datum;Name;Zahlungszweck;Betrag;Währung;Betrag CHF\n10.03.2026;Otto Muster;Salsa;180.00;EUR;\n09.03.2026;Vera Beispiel;Salsa;180.00;CHF;180.00\n05.03.2026;Musterladen;Einkauf;-20.00;CHF;-20.00\n04.03.2026;Eva Beispiel;Tango;180.00;CHF;180.00\n"];
        $table = "Datum;Name;Zahlungszweck;Betrag\n";
        yield 'second account in euros' => ["Konto CHF\n".$table.self::BOOKED."\nKonto EUR\n".$table.self::OPEN];
        yield 'second account in euros, in one table' => [$table."Konto CHF;;;\n".self::BOOKED."Konto EUR;;;\n".self::OPEN];
    }

    #[DataProvider('files')]
    public function test_money_that_is_not_there_does_not_count(string $csv): void
    {
        $sure = $this->sure($this->read($csv));

        self::assertContains('Vera Beispiel', $sure);
        self::assertContains('Eva Beispiel', $sure);
        self::assertSame([], preg_grep('/Otto/', $sure));
    }

    #[DataProvider('filesOfOneKind')]
    public function test_a_list_that_is_no_statement_credits_nobody(string $csv): void
    {
        try {
            self::assertSame([], $this->sure($this->read($csv)));
        } catch (UnreadableStatement $refusal) {
            self::assertSame(UnreadableStatement::UNKNOWN_FORMAT, $refusal->reason);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function filesOfOneKind(): iterable
    {
        yield 'pending only' => ["Vorgemerkte Umsätze\n\n".self::HEADER.self::OPEN];
        yield 'filtered by the state' => ["Konto;123\nStatus;vorgemerkt\n\n".self::HEADER.self::OPEN];
        yield 'pending ones included, without a mark' => ["Vorgemerkte Umsätze;ja\n\n".self::HEADER.self::OPEN.self::BOOKED];
        yield 'payments to people, without a sign' => ["Ausführungsdatum;Empfänger;Zahlungszweck;Betrag;Währung\n10.03.2026;Otto Muster;Lohn;180.00;CHF\n"];
        yield 'from and to' => ["Date;From;To;Message;Amount CHF\n10.03.2026;Studio;Otto Muster;Lohn;180.00\n09.03.2026;Vera Beispiel;Studio;Salsa;180.00\n"];
        yield 'nothing says which is money out' => ["Datum;Name;Text;Betrag CHF;Farbe\n10.03.2026;Otto Muster;Lohn;180.00;rot\n09.03.2026;Vera Beispiel;Salsa;180.00;grün\n"];
        yield 'days to come' => [str_replace('Datum', 'Geplant am', self::HEADER).self::OPEN.self::BOOKED];
        yield 'bills' => ["Datum;Name;Text;Betrag CHF;Bezahlt\n10.03.2026;Otto Muster;Salsa;180.00;nein\n"];
        yield 'standing orders' => ["Datum;Name;IBAN;Zahlungszweck;Betrag;Währung;Rhythmus\n15.03.2026;Otto Muster;;Salsa;180.00;CHF;monatlich\n"];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ordinaryFiles(): iterable
    {
        foreach (['Vorgemerkte Umsätze;nein', 'Ohne vorgemerkte Umsätze', 'Status;alle', 'Umsätze', 'Vorgemerkte und noch nicht gebuchte Umsätze sind nicht Bestandteil dieser Übersicht.'] as $line) {
            yield $line => ["$line\n\n".self::HEADER.self::BOOKED];
        }
        yield 'first one pending' => [self::HEADER."offen;Otto Muster;Salsa;180.00\n".self::BOOKED];
        yield 'a tag in every row' => [str_replace("\n", ";G\n", self::HEADER.self::BOOKED)];
        yield 'many tags' => [self::HEADER."09.03.2026;Vera Beispiel;A;180.00\n05.03.2026;Musterladen;B;-20.00\n04.03.2026;Eva Beispiel;C;180.00\n"];
        yield 'a sign that the balance explains' => ["Datum;Name;Zahlungszweck;Betrag CHF;Saldo CHF;\n09.03.2026;Vera Beispiel;Salsa;180.00;1340.00;*\n05.03.2026;Musterladen;Einkauf;-20.00;1160.00;\n04.03.2026;Eva Beispiel;Tango;180.00;1180.00;\n03.03.2026;Musterladen;Einkauf;-20.00;1000.00;\n"];
        yield 'no sign, but the kind' => ["Datum;Name;Art;Betrag CHF\n09.03.2026;Vera Beispiel;Gutschrift;180.00\n04.03.2026;Eva Beispiel;Zahlungseingang;180.00\n"];
    }

    #[DataProvider('ordinaryFiles')]
    public function test_an_ordinary_file_raises_no_doubt(string $csv): void
    {
        $sure = $this->sure($this->read($csv));

        self::assertContains('Vera Beispiel', $sure);
        if (!str_contains($csv, 'Saldo')) {
            self::assertContains('Eva Beispiel', $sure);
        }
    }

    /**
     * @return list<string> who paid without any doubt
     */
    private function sure(ParsedStatement $statement): array
    {
        $lines = array_filter($statement->lines, static fn (StatementLine $line): bool => $line->amount > 0 && !$line->isDoubtful && !$line->isReversal && 'CHF' === $line->currency);

        return array_values(array_map(static fn (StatementLine $line): string => $line->payerName.(str_contains($line->text, 'Otto') ? ' Otto' : ''), $lines));
    }

    private function read(string $csv): ParsedStatement
    {
        return new StatementReader()->read($csv, 'CHF');
    }
}
