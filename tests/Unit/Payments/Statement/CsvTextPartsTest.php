<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payments\Statement;

use App\Payments\Service\Statement\StatementLine;
use App\Payments\Service\Statement\StatementReader;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Payments that banks spread over several rows, and the payer inside the text.
 */
final class CsvTextPartsTest extends TestCase
{
    public function test_a_line_that_is_nothing_but_the_reference_stays_in_the_text(): void
    {
        $lines = $this->lines("IBAN;Booked At;Text;Credit/Debit Amount;Balance;Valuta Date\n"
            ."CH2908999100200300401;2026-01-05 00:00:00.0;Gutschrift Vera Beispiel;150;1150;2026-01-05 00:00:00.0\n"
            .";;Musterweg 4 3999 Musterwil;;;\n"
            .";;210000000003139471430009017;;;\n"
            .";;2026;;;\n"
            .";;Salsa Montag;;;\n"
            ."CH2908999100200300401;2026-01-04 00:00:00.0;Einkauf;-20;1000;2026-01-04 00:00:00.0\n");

        self::assertSame('Gutschrift Vera Beispiel Musterweg 4 3999 Musterwil 210000000003139471430009017 2026 Salsa Montag', $lines[0]->text);
        self::assertSame('Vera Beispiel', $lines[0]->payerName);
    }

    public function test_the_payments_of_a_total_count_and_the_total_does_not(): void
    {
        $lines = $this->lines($this->collective('100', '50'));

        self::assertSame([10000, 5000, -2000], array_map(static fn (StatementLine $line): int => $line->amount, $lines));
        self::assertSame(['Vera Beispiel', 'Otto Muster'], [$lines[0]->payerName, $lines[1]->payerName]);
        self::assertSame('2026-01-05', $lines[1]->bookedOn->format('Y-m-d'));
        self::assertStringContainsString('21 00000 00003 13947 14300 09017', $lines[0]->text);
        self::assertStringNotContainsString('21 00000 00003 13947 14300 09017', $lines[1]->text);
    }

    #[TestWith(['vorgemerkt'])]
    #[TestWith(['offen'])]
    public function test_money_without_a_value_date_yet_has_not_arrived(string $valueDate): void
    {
        $lines = $this->lines("Buchung ;Valuta;Sender / Empfänger;Verwendungszweck;Betrag;Währung\n"
            ."06.01.2026;$valueDate;Vera Beispiel;Salsa;95,00;EUR\n05.01.2026;05.01.2026;Otto Muster;Salsa;95,00;EUR\n04.01.2026;04.01.2026;Laden;Einkauf;-20,00;EUR\n");

        self::assertSame(['Otto Muster', 'Laden'], array_map(static fn (StatementLine $line): ?string => $line->payerName, $lines));
    }

    /**
     * @param list<string> $parts
     * @param list<int>    $expected
     */
    #[TestWith([['100', '50'], [10000, 5000, -2000]])]
    #[TestWith([['100', '', '50'], [10000, 5000, -2000]])]
    #[TestWith([['150'], [15000, -2000]])]
    #[TestWith([['100', '49'], [15000, -2000]])]
    #[TestWith([['', '150'], [15000, -2000]])]
    public function test_amounts_of_a_total_in_a_column_for_text(array $parts, array $expected): void
    {
        $rows = '';
        foreach ($parts as $i => $part) {
            $rows .= " ; ;Gutschrift / 99900010$i Auftraggeber: Vera Beispiel, Musterweg 4, 3999 Musterwil Mitteilung: Salsa $i;$part; ; ; \n";
        }
        $lines = $this->lines("Buchung;Valuta;Buchungstext;Detail;Gutschrift;Belastung;Saldo (CHF)\n"
            ."05.01.2026;05.01.2026;Sammelgutschrift / 999000100; ;150; ;1150\n$rows"."04.01.2026;04.01.2026;Einkauf; ; ;20;1000\n");

        self::assertSame($expected, array_map(static fn (StatementLine $line): int => $line->amount, $lines));
        self::assertSame([], array_filter(array_keys($parts), static fn (int $i): bool => !array_any($lines, static fn (StatementLine $line): bool => str_contains($line->text, "Salsa $i"))));
    }

    #[TestWith(['100', '49'])]
    #[TestWith(['100', '5x'])]
    public function test_payments_that_do_not_add_up_leave_the_total(string $first, string $second): void
    {
        $lines = $this->lines($this->collective($first, $second));

        self::assertSame([15000, -2000], array_map(static fn (StatementLine $line): int => $line->amount, $lines));
        self::assertStringContainsString('Vera Beispiel', $lines[0]->text);
    }

    #[TestWith(['Gutschrift / Ref.-Nr.  999000111 Vera Beispiel Musterweg 4 3999 Musterwil Mitteilung: Salsa, Otto M.', 'Vera Beispiel'])]
    #[TestWith(['Gutschrift / Ref.-Nr.  999000111 Beispiel, Vera Alte Dorfstrasse 4a 3999 Musterwil Mitteilung: Salsa', 'Beispiel, Vera'])]
    #[TestWith(['Gutschrift / Ref.-Nr. 999000111 Tanzverein Musterstrasse 4 3999 Musterwil', 'Tanzverein'])]
    #[TestWith(['Gutschrift / Ueberweisung Ref.-Nr. 9990001 Vera Beispiel Musterstrasse 4 3999 Musterwil 10er Abo', 'Vera Beispiel'])]
    #[TestWith(['Gutschrift Otto von Muster Rue du Lac 12 3999 Musterwil Salsa', 'Otto von Muster'])]
    #[TestWith(['Gutschrift QR-Rechnung / Ref.-Nr. 999000111, Vera Beispiel, Am Bach 4, 3999 Musterwil, Mitteilung: Salsa, Otto M.', 'Vera Beispiel'])]
    #[TestWith(['Beispiel, Vera, Musterweg 4, 3999 Musterwil, CH2908999100200300401 Salsa', 'Beispiel, Vera'])]
    #[TestWith(['Auftraggeber: Vera BeispielKto/IBAN: DE79999000101000200030 BLZ/BIC: XXXXXXXX Buchungstext: Salsa', 'Vera Beispiel'])]
    #[TestWith(['Absender: Vera Beispiel Zahlungsgrund: Salsa Kundenreferenz: 12', 'Vera Beispiel'])]
    #[TestWith(['Mittente: Vera Beispiel Causale: Salsa', 'Vera Beispiel'])]
    // Where the name ends is a guess: nobody is better than somebody else.
    #[TestWith(['VERA BEISPIEL SALSA MONTAG End-to-End-Ref.: NOTPROVIDED Kundenreferenz: 260101', null])]
    #[TestWith(['Gutschrift Salsa 12 Lektionen', null])]
    public function test_the_payer_inside_the_text(string $text, ?string $payer): void
    {
        $lines = $this->lines("Buchung;Buchungstext;Belastung;Gutschrift;Saldo CHF;\n05.01.2026;\" $text \";;150.00;1'150.00;\n04.01.2026;\"Einkauf\";20.00;;1'000.00;\n");

        self::assertSame($payer, $lines[0]->payerName);
        self::assertSame((string) preg_replace('/\s+/', ' ', $text), $lines[0]->text);
    }

    public function test_how_the_bank_sorts_a_booking_is_not_what_the_payer_wrote(): void
    {
        $lines = $this->lines("Datum;Name;Verwendungszweck;Kategorie;Unterkategorie;Notiz;Betrag;Währung\n"
            ."05.01.2026;Vera Beispiel;Salsa;Einkommen;Selbstständige Einkünfte;n/a;95,00;EUR\n04.01.2026;Laden;Einkauf;Ausgaben;Haushalt;n/a;-20,00;EUR\n");

        self::assertSame(['Salsa', 'Einkauf'], array_map(static fn (StatementLine $line): string => $line->text, $lines));
    }

    private function collective(string $first, string $second): string
    {
        return "Auftragsdatum;Buchungstext;Betrag Einzelzahlung (CHF);Belastungsbetrag (CHF);Gutschriftsbetrag (CHF);Valutadatum;Saldo (CHF)\n"
            ."05.01.2026;\"Gutschrift QR-Rechnungen\nAnzahl Buchungen: 2 / Ref.-Nr. 999000100\";;;150;05.01.2026;1150\n"
            .";\"Gutschrift QR-Rechnung / Ref.-Nr.  999000101\nVera Beispiel\nMusterweg 4\n3999 Musterwil\nReferenz: 21 00000 00003 13947 14300 09017\";$first;;;;\n"
            .";\"Gutschrift QR-Rechnung / Ref.-Nr.  999000102\nOtto Muster\nMusterweg 5\n3999 Musterwil\nMitteilung: Salsa\";$second;;;;\n"
            ."04.01.2026;\"Einkauf\";;20;;04.01.2026;1000\n";
    }

    /**
     * @return list<StatementLine>
     */
    private function lines(string $csv): array
    {
        $statement = new StatementReader()->read($csv);
        self::assertSame(0, $statement->unreadable);

        return $statement->lines;
    }
}
