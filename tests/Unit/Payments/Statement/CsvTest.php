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

final class CsvTest extends TestCase
{
    private const OWN = 'DE79999000101000200030';
    private const PAYER = 'DE41999000107000000011';
    private const HEADER = "Datum;Name;Text;Betrag;Währung\n";

    public function test_mixed_line_endings_quoted_newlines_delimiters_and_empty_trailing_columns(): void
    {
        $statement = $this->read(
            "Datum;Name;Text;Betrag;Währung;;\r\n"
            ."05.01.2026;\"Muster; Anna\";\"Salsa \"\"Mo\"\"\r\nzweite Zeile; Ende\";150,00;EUR;;\r"
            ."06.01.2026;Huber;x;-20,00;EUR\n\r\n",
        );

        self::assertSame(['2026-01-05 15000 EUR', '2026-01-06 -2000 EUR'], $this->summary($statement));
        self::assertSame('Muster; Anna', $statement->lines[0]->payerName);
        self::assertSame('Salsa "Mo" zweite Zeile; Ende', $statement->lines[0]->text);
    }

    #[TestWith(['UTF-8', ''])]
    #[TestWith(['UTF-8', "\u{FEFF}"])]
    #[TestWith(['Windows-1252', ''])]
    #[TestWith(['UTF-16LE', "\xFF\xFE"])]
    #[TestWith(['UTF-16BE', "\xFE\xFF"])]
    #[TestWith(['UTF-16LE', ''])]
    public function test_every_encoding_gives_the_same_text(string $encoding, string $mark): void
    {
        $bytes = $mark.mb_convert_encoding(self::HEADER."05.01.2026;Zoë Müller;Grüße;1’150.00;CHF\n", $encoding, 'UTF-8');
        $statement = $this->read($bytes);

        self::assertSame(['2026-01-05 115000 CHF'], $this->summary($statement));
        self::assertSame('Zoë Müller', $statement->lines[0]->payerName);
        self::assertSame('Grüße', $statement->lines[0]->text);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function amounts(): iterable
    {
        yield 'german' => ['1.234,56', 123456];
        yield 'swiss' => ["1'234.56", 123456];
        yield 'swiss typographic' => ['1’234.56', 123456];
        yield 'english' => ['"1,234.56"', 123456];
        yield 'spaces' => ["1\u{A0}234,56", 123456];
        yield 'millions' => ['1.234.567,00', 123456700];
        yield 'one decimal' => ['-19,2', -1920];
        yield 'whole' => ['120', 12000];
        yield 'swiss dash' => ['120.-', 12000];
        yield 'swiss long dash' => ['-120.–', -12000];
        yield 'german dashes' => ['120,--', 12000];
        yield 'trailing minus' => ['120,50-', -12050];
        yield 'plus' => ['+120,50', 12050];
        yield 'unicode minus' => ["\u{2212}120,50", -12050];
        yield 'currency behind' => ['-120,50 EUR', -12050];
        yield 'currency in front' => ['€ -120,50', -12050];
        yield 'letters' => ['120,50 S', -12050];
        yield 'excel formula' => ['="120,50"', 12050];
    }

    #[DataProvider('amounts')]
    public function test_notations_of_amounts(string $cell, int $cents): void
    {
        $statement = $this->read(self::HEADER."05.01.2026;A;x;$cell;EUR\n");

        self::assertSame([$cents], array_map(static fn (StatementLine $l): int => $l->amount, $statement->lines));
    }

    #[TestWith(['1.234'])]
    #[TestWith(['"1,234"'])]
    #[TestWith(['12.345.6'])]
    #[TestWith(['12,3456'])]
    #[TestWith(['1 2 3'])]
    #[TestWith(['--5,00'])]
    #[TestWith(['12. Mai'])]
    #[TestWith(['1,5E+3'])]
    #[TestWith(['(5,00)'])]
    #[TestWith(['ca. 5'])]
    public function test_an_amount_that_is_not_certain_is_counted_and_not_read(string $cell): void
    {
        $statement = $this->read(self::HEADER."05.01.2026;A;x;$cell;EUR\n05.01.2026;B;x;5;EUR\n");

        self::assertSame(['2026-01-05 500 EUR'], $this->summary($statement));
        self::assertSame(1, $statement->unreadable);
    }

    public function test_the_other_amounts_decide_what_a_single_separator_means(): void
    {
        self::assertSame([100000, -1250], $this->cents($this->read(self::HEADER."05.01.2026;A;x;1.000;EUR\n05.01.2026;B;x;-12,5;EUR\n")));

        $contradicting = $this->read(self::HEADER."05.01.2026;A;x;1.000;EUR\n05.01.2026;B;x;-12.5;EUR\n");
        self::assertSame([-1250], $this->cents($contradicting));
        self::assertSame(1, $contradicting->unreadable);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function dates(): iterable
    {
        yield 'dots' => ['31.12.2026', '2026-12-31'];
        yield 'dots, always day first' => ['03.04.2026', '2026-04-03'];
        yield 'short' => ['3.4.26', '2026-04-03'];
        yield 'iso' => ['2026-04-03', '2026-04-03'];
        yield 'iso with time' => ['2026-04-03T23:59:59+02:00', '2026-04-03'];
        yield 'raiffeisen' => ['2026-04-03 00:00:00.0', '2026-04-03'];
        yield 'compact' => ['20260403', '2026-04-03'];
        yield 'day first' => ['31/12/2026', '2026-12-31'];
        yield 'month first' => ['12/31/2026', '2026-12-31'];
        yield 'both the same' => ['05/05/2026', '2026-05-05'];
        yield 'words' => ['3. März 2026', '2026-03-03'];
        yield 'undecidable' => ['03/04/2026', null];
        yield 'excel number' => ['46115', null];
        yield 'no such day' => ['31.02.2026', null];
        yield 'without a year' => ['03.04.', null];
    }

    #[DataProvider('dates')]
    public function test_notations_of_dates(string $cell, ?string $date): void
    {
        $bytes = self::HEADER."$cell;A;x;5,00;EUR\n";
        if (null === $date) {
            $this->assertRefused($bytes);

            return;
        }

        self::assertSame([$date.' 500 EUR'], $this->summary($this->read($bytes)));
    }

    public function test_one_date_decides_the_order_for_all_others_and_a_contradiction_refuses(): void
    {
        $row = static fn (string $date): string => "$date;A;x;5,00;EUR\n";

        self::assertSame(['2026-04-03 500 EUR', '2026-04-13 500 EUR'], $this->summary($this->read(self::HEADER.$row('03/04/2026').$row('13/04/2026'))));
        self::assertSame(['2026-03-04 500 EUR', '2026-04-13 500 EUR'], $this->summary($this->read(self::HEADER.$row('03/04/2026').$row('04/13/2026'))));
        $this->assertRefused(self::HEADER.$row('13/04/2026').$row('04/13/2026'));
        // Excel changed the dates it understood and left the others.
        $this->assertRefused(self::HEADER.$row('2026-03-04').$row('13/04/2026'));
    }

    public function test_the_value_date_helps_to_decide_the_order(): void
    {
        $statement = $this->read("Buchungstag;Valuta;Text;Betrag;Währung\n03/04/2026;31/03/2026;x;5,00;EUR\n");

        self::assertSame(['2026-04-03 500 EUR'], $this->summary($statement));
    }

    public function test_soll_and_haben_give_the_sign(): void
    {
        $statement = $this->read(
            "Buchungstag;Text;Umsatz;Währung;S/H\n05.01.2026;a;150,00;EUR;H\n05.01.2026;b;20,00;EUR;S\n05.01.2026;c;30,00;EUR;\n",
        );
        self::assertSame([15000, -2000], $this->cents($statement));
        self::assertSame(1, $statement->unreadable);

        $words = $this->read("Buchungstag;Art;Text;Betrag;Währung\n05.01.2026;Gutschrift;a;150,00;EUR\n05.01.2026;Belastung;b;20,00;EUR\n");
        self::assertSame([15000, -2000], $this->cents($words));

        $contradiction = $this->read("Buchungstag;Text;Umsatz;Währung;S/H\n05.01.2026;a;-150,00;EUR;H\n05.01.2026;b;-20,00;EUR;S\n");
        self::assertSame([-2000], $this->cents($contradiction));
        self::assertSame(1, $contradiction->unreadable);
    }

    public function test_credit_and_debit_columns(): void
    {
        $header = "Datum;Text;Belastung CHF;Gutschrift CHF\n";
        self::assertSame(
            ['2026-01-05 15000 CHF', '2026-01-05 -2000 CHF'],
            $this->summary($this->read($header."05.01.2026;a;;150.00\n05.01.2026;b;20.00;0.00\n")),
        );
        self::assertSame([15000, -2000], $this->cents($this->read($header."05.01.2026;a;;150.00\n05.01.2026;b;-20.00;\n")));

        $uncertain = $this->read($header."05.01.2026;a;20.00;150.00\n05.01.2026;b;;-10.00\n05.01.2026;c;20.00;\n05.01.2026;d;30.00;\n05.01.2026;e;-40.00;\n");
        self::assertSame([-2000, -3000], $this->cents($uncertain));
        self::assertSame(3, $uncertain->unreadable);
    }

    public function test_money_out_without_a_sign_refuses_the_file(): void
    {
        $this->assertRefused("Datum;Vorgang;Text;Betrag;Währung\n05.01.2026;Lastschrift;Strom;50,00;EUR\n05.01.2026;Gehalt;x;150,00;EUR\n");
        // The transaction history of Wise has unsigned amounts in both directions.
        $this->assertRefused("ID,Status,Direction,\"Created on\",\"Source name\",\"Source amount (after fees)\",\"Source currency\"\nT-1,COMPLETED,OUT,\"2026-01-15 09:30:00\",Anna,95.00,EUR\n");
    }

    public function test_the_running_balance_proves_the_signs(): void
    {
        $header = "Datum;Text;Betrag;Saldo;Währung\n";
        $rows = "07.01.2026;c;-30,00;1100,00;EUR\n06.01.2026;b;150,00;1130,00;EUR\n05.01.2026;a;-20,00;980,00;EUR\n";

        self::assertSame([-3000, 15000, -2000], $this->cents($this->read($header.$rows)));

        // Written the other way round: money out is positive.
        $this->assertRefused($header.strtr($rows, [';-30' => ';30', ';150' => ';-150', ';-20' => ';20']));

        $oneWrong = $this->read($header."08.01.2026;d;40,00;1140,00;EUR\n".str_replace(';150', ';-150', $rows));
        self::assertSame([4000, -3000, -2000], $this->cents($oneWrong));
        self::assertSame(1, $oneWrong->unreadable);

        // Rows left out by a filter prove nothing.
        self::assertSame([-3000, -2000], $this->cents($this->read($header."07.01.2026;c;-30,00;1100,00;EUR\n05.01.2026;a;-20,00;980,00;EUR\n")));
    }

    public function test_payments_repeated_below_their_total_do_not_count_twice(): void
    {
        $header = "Datum;Text;Betrag;Saldo;Währung\n";
        $batch = "06.01.2026;Sammelgutschrift;300,00;1280,00;EUR\n06.01.2026;Anna;150,00;;EUR\n06.01.2026;Eva;150,00;;EUR\n";
        $statement = $this->read($header."07.01.2026;c;-30,00;1250,00;EUR\n".$batch."05.01.2026;a;-20,00;980,00;EUR\n04.01.2026;a;-20,00;1000,00;EUR\n");

        self::assertSame([-3000, 30000, -2000, -2000], $this->cents($statement));
        self::assertSame(2, $statement->unreadable);

        // The balance only once a day is something else.
        $daily = $this->read($header."06.01.2026;x;300,00;1580,00;EUR\n06.01.2026;Anna;150,00;;EUR\n06.01.2026;Eva;150,00;;EUR\n05.01.2026;a;-20,00;980,00;EUR\n");
        self::assertSame([30000, 15000, 15000, -2000], $this->cents($daily));
        self::assertSame(0, $daily->unreadable);
    }

    /**
     * Header variants of banks without an own fixture; each has 150 in and 20 out unless told otherwise.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function variants(): iterable
    {
        $expected = [
            'bancastato' => ['2026-01-05 115000 CHF', '2026-01-04 -2000 CHF'],
            'db-en' => ['2026-01-15 115000 EUR', '2026-01-04 -2000 EUR'],
            'ubs-fr' => ['2026-01-05 15000 CHF', '2026-01-05 15000 CHF', '2026-01-04 -2000 CHF'],
        ];
        foreach (glob(__DIR__.'/../../../Fixtures/Payments/statements/variants/*.csv') ?: [] as $path) {
            $name = basename($path, '.csv');
            if (!\in_array($name, ['1822', 'pf-2016', 'wise-history'], true)) {
                $currency = preg_match('/^(bancastato|cs|migros|pf|raiff|ubs|zkb)/', $name) ? 'CHF' : 'EUR';
                yield $name => [$path, $expected[$name] ?? ["2026-01-05 15000 $currency", "2026-01-04 -2000 $currency"]];
            }
        }
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('variants')]
    public function test_other_headers(string $path, array $expected): void
    {
        $statement = $this->read((string) file_get_contents($path));

        self::assertSame($expected, $this->summary($statement));
        self::assertSame(0, $statement->unreadable);
    }

    #[TestWith(['1822'])]
    #[TestWith(['pf-2016'])]
    #[TestWith(['wise-history'])]
    public function test_headers_that_leave_currency_or_sign_open_are_refused(string $name): void
    {
        $this->assertRefused((string) file_get_contents(__DIR__.'/../../../Fixtures/Payments/statements/variants/'.$name.'.csv'));
    }

    public function test_a_lost_header_does_not_turn_the_balance_into_payments(): void
    {
        $own = 'CH2908999100200300401';
        $statement = (new StatementReader())->read("$own;05.01.2026;a;x;280;4301.45;05.01.2026\n$own;04.01.2026;b;x;-20;4021.45;04.01.2026\n", 'CHF');
        self::assertSame(['2026-01-05 28000 CHF', '2026-01-04 -2000 CHF'], $this->summary($statement));

        $this->assertRefused("$own;05.01.2026;a;x;280;4301.45;05.01.2026\n");
    }

    public function test_the_last_row_of_a_cut_file_is_not_trusted(): void
    {
        $statement = $this->read("Datum;Text;Betrag;Währung;Info\n05.01.2026;a;20,00;EUR;x\n04.01.2026;b;20,00;EUR;x\n03.01.2026;c;1");

        self::assertSame([2000, 2000], $this->cents($statement));
        self::assertSame(1, $statement->unreadable);
    }

    public function test_balances_and_totals_are_no_payments(): void
    {
        $statement = $this->read(
            "Buchungstag;Text;Umsatz;Währung;S/H\n01.01.2026;Anfangssaldo;1.000,00;EUR;H\n05.01.2026;Salsa;150,00;EUR;H\n"
            ."05.01.2026;Endsaldo;1.150,00;EUR;H\n;Total;150,00;EUR;H\nSumme;;150,00;EUR;H\n",
        );

        self::assertSame([15000], $this->cents($statement));
        self::assertSame(0, $statement->unreadable);
    }

    #[TestWith(['Umsatz vorgemerkt'])]
    #[TestWith(['Vorgemerkt'])]
    #[TestWith(['PENDING'])]
    #[TestWith(['Offen'])]
    #[TestWith(['Storniert'])]
    public function test_a_row_that_is_not_booked_is_left_out(string $status): void
    {
        $statement = $this->read("Buchungstag;Text;Betrag;Währung;Status\n05.01.2026;a;150,00;EUR;$status\n05.01.2026;b;20,00;EUR;Gebucht\n");

        self::assertSame([2000], $this->cents($statement));
        self::assertSame(0, $statement->unreadable);
    }

    public function test_an_unknown_status_among_known_ones_is_not_trusted(): void
    {
        $statement = $this->read("Buchungstag;Text;Betrag;Währung;Status\n05.01.2026;a;150,00;EUR;Neuartig\n05.01.2026;b;20,00;EUR;Gebucht\n");

        self::assertSame([2000], $this->cents($statement));
        self::assertSame(1, $statement->unreadable);
    }

    public function test_a_batch_is_split_when_its_details_add_up(): void
    {
        $header = "\"Datum\";\"Buchungstext\";\"Whg\";\"Betrag Detail\";\"ZKB-Referenz\";\"Belastung CHF\";\"Gutschrift CHF\";\"Valuta\";\"Zahlungszweck\"\n";
        $batch = "05.01.2026;Gutschriften (2);;;Z1;;300.00;05.01.2026;\n;Hans Meier, 8000 Zürich;CHF;100.00;;;;;Salsa\n";
        $statement = $this->read($header.$batch.";Eva Huber, 8001 Zürich;CHF;200.00;;;;;Tango\n04.01.2026;Belastung;;;Z2;10.00;;04.01.2026;Miete\n");

        self::assertSame([10000, 20000, -1000], $this->cents($statement));
        self::assertSame(['Hans Meier', 'Eva Huber', null], array_map(static fn (StatementLine $l): ?string => $l->payerName, $statement->lines));
        self::assertSame('Eva Huber, 8001 Zürich Tango Gutschriften (2)', $statement->lines[1]->text);
        self::assertSame('Z1', $statement->lines[1]->bankReference);

        $incomplete = $this->read($header.$batch."04.01.2026;Belastung;;;Z2;10.00;;04.01.2026;Miete\n");
        self::assertSame([-1000], $this->cents($incomplete));
        self::assertSame(1, $incomplete->unreadable);
    }

    #[TestWith([';;Tanzweg 1 RF18;;;'])]
    #[TestWith([';Tanzweg 1 RF18;;;;'])]
    #[TestWith(['Tanzweg 1 RF18;;;;;'])]
    public function test_a_row_without_a_date_continues_the_text_wherever_it_stands(string $row): void
    {
        $own = 'CH2908999100200300401';
        $statement = $this->read(
            "IBAN;Booked At;Text;Credit/Debit Amount;Balance;Valuta Date\n$own;2026-01-05 00:00:00.0;Gutschrift Anna Muster;150;1150;2026-01-05 00:00:00.0\n"
            ."$row\n\nDies ist eine Fusszeile;;;;;\n",
        );

        self::assertSame(['2026-01-05 15000 CHF'], $this->summary($statement));
        self::assertSame('Gutschrift Anna Muster Tanzweg 1 RF18', $statement->lines[0]->text);
    }

    public function test_the_day_of_the_order_is_not_a_booking_date(): void
    {
        $header = "Data dell'operazione;Data di registrazione;Data di valuta;Moneta;Addebito;Accredito;N. di transazione;Descrizione1;Descrizione2;Descrizione3\n";
        $statement = $this->read($header."2026-01-06;;;CHF;;150.00;T1;Anna;;\n2026-01-05;2026-01-07;2026-01-07;CHF;;20.00;T2;Eva;;\n");

        self::assertSame(['2026-01-07 2000 CHF'], $this->summary($statement));
        self::assertSame(0, $statement->unreadable);
    }

    public function test_the_own_account_is_never_the_payers(): void
    {
        $statement = $this->read(
            'IBAN Auftragskonto;Buchungstag;Text;Betrag;Währung'."\n".self::OWN.';05.01.2026;Gutschrift auf '.self::OWN.";150,00;EUR\n"
            .self::OWN.';05.01.2026;von '.self::PAYER.";150,00;EUR\n",
        );

        self::assertSame(self::OWN, $statement->accountIban);
        self::assertSame([null, self::PAYER], array_map(static fn (StatementLine $l): ?string => $l->payerIban, $statement->lines));

        // Without knowing the own account, an IBAN in the text is anybody's.
        $unknown = $this->read("Buchungstag;Text;Betrag;Währung\n05.01.2026;Gutschrift auf ".self::OWN.";150,00;EUR\n");
        self::assertNull($unknown->lines[0]->payerIban);
    }

    public function test_only_pending_rows_are_not_read_by_their_value_date(): void
    {
        $header = "Buchungstag;Wertstellung (Valuta);Buchungstext;Umsatz in EUR\n";
        self::assertSame([], $this->read($header."offen;05.01.2026;a;150,00\noffen;--;b;10,00\n")->lines);

        $empty = $this->read($header.";05.01.2026;a;150,00\n");
        self::assertSame([], $empty->lines);
        self::assertSame(1, $empty->unreadable);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function filesWithoutCurrency(): iterable
    {
        yield 'plain' => ["Datum;Text;Betrag\n05.01.2026;Salsa;150.00\n04.01.2026;Miete;-20.00\n"];
        yield 'PostFinance 2016' => [(string) file_get_contents(__DIR__.'/../../../Fixtures/Payments/statements/variants/pf-2016.csv')];
        yield 'Migros Bank, French' => ["\"Description:\";\"Compte courant\"\n;\n\"Date\";\"Libellé\";\"Message\";\"Numéro de référence\";\"Montant\";\"Valeur\"\n"
            ."\"05.01.2026\";\"Anna, Rue 1, 1000 Lausanne\";\"Salsa\";\"\";\"150,00\";\"05.01.2026\"\n\"04.01.2026\";\"Shop\";\"\";\"\";\"-20,00\";\"04.01.2026\"\n"];
        yield 'BCV' => ["Curr. : ;;;;;\n;;;;;\nExecution date;Transactions;Debit;Credit;Value date;Balance\n"
            ."05.01.2026;Anna;;1'150.00;05.01.2026;\n04.01.2026;Shop;20.00;;04.01.2026;\n"];
        yield 'purchase abroad' => ["Datum;Text;Betrag\n05.01.2026;Salsa;150.00\n04.01.2026;Kauf EUR 19.00 Kurs 1.05;-20.00\n"];
    }

    #[DataProvider('filesWithoutCurrency')]
    public function test_the_accounts_currency_fills_in_when_the_file_names_none(string $bytes): void
    {
        $statement = (new StatementReader())->read($bytes, 'CHF');

        self::assertSame(['CHF', 'CHF'], array_map(static fn (StatementLine $l): string => $l->currency, $statement->lines));
        self::assertSame(-2000, $statement->lines[1]->amount);
        self::assertSame(0, $statement->unreadable);
        $this->assertRefused($bytes);
    }

    public function test_a_stated_currency_and_the_country_of_the_account_win_over_the_callers(): void
    {
        $read = static fn (string $bytes): array => array_map(static fn (StatementLine $l): string => $l->currency, (new StatementReader())->read($bytes, 'CHF')->lines);

        self::assertSame(['EUR'], $read(self::HEADER."05.01.2026;A;x;150;EUR\n"));
        self::assertSame(['EUR'], $read("Datum;Text;Betrag EUR\n05.01.2026;Salsa;150.00\n"));
        self::assertSame(['EUR'], $read("Umsätze in EUR\n\nDatum;Text;Betrag\n05.01.2026;Salsa;150.00\n"));
        self::assertSame(['EUR'], $read('Konto;'.self::OWN."\n\nDatum;Text;Betrag\n05.01.2026;Salsa;150.00\n"));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function signsOfAnotherCurrency(): iterable
    {
        $table = "Datum;Text;Betrag\n05.01.2026;Salsa;150.00\n04.01.2026;Miete;-20.00\n";
        yield 'decimal comma' => [str_replace('.00', ',00', $table), 'CHF'];
        yield 'apostrophe' => [str_replace('150.00', "1'150.00", $table), 'EUR'];
        yield 'German header words' => [str_replace('Datum', 'Buchungstag', $table), 'CHF'];
        yield 'German bank' => ["Deutsche Bank\n\n".$table, 'CHF'];
        yield 'Swiss bank' => ["UBS Switzerland AG\n\n".$table, 'EUR'];
        yield 'euro account of PostFinance' => ["Konto: 91-234567-8\n\n".$table, 'CHF'];
        yield 'two currencies above the table' => ["EUR oder CHF\n\n".$table, 'CHF'];
        yield 'label with a currency we do not know' => ["Währung:;XAU\n\n".$table, 'CHF'];
        yield 'the booked amount in the text' => [str_replace('Miete', 'Miete EUR 20.00', $table), 'CHF'];
        yield 'the booked amount in the text, euro sign' => [str_replace('Salsa', 'Salsa 150,00 €', $table), 'CHF'];
        yield 'most accounts abroad' => [str_replace('Salsa', 'Salsa '.self::PAYER, $table), 'CHF'];
        yield 'SEPA in every row' => [str_replace(['Salsa', 'Miete'], 'SEPA-Zahlung', $table), 'CHF'];
        yield 'a column we do not know' => ["Datum;Text;Betrag;Geld\n05.01.2026;Salsa;150.00;EUR\n04.01.2026;Miete;-20.00;EUR\n", 'CHF'];
        yield 'stated for some rows only' => [self::HEADER."05.01.2026;A;x;150.00;EUR\n04.01.2026;B;x;150.00;\n", 'CHF'];
        yield 'Swiss account of a euro file' => ['Konto;CH2908999100200300401'."\n\n".str_replace('Salsa', 'Salsa EUR 150.00', $table), 'CHF'];
    }

    #[DataProvider('signsOfAnotherCurrency')]
    public function test_a_sign_of_another_currency_refuses_the_callers(string $bytes, string $fallback): void
    {
        $this->expectExceptionObject(new UnreadableStatement(UnreadableStatement::UNKNOWN_FORMAT, 'no currency, and signs of another one than '.$fallback));
        (new StatementReader())->read($bytes, $fallback);
    }

    public function test_money_in_that_names_another_currency_is_not_trusted(): void
    {
        $rows = "05.01.2026;Gutschrift EUR 160.00 Kurs 0.94;150.00\n04.01.2026;Miete;-20.00\n03.01.2026;Salsa;150.00\n";
        $statement = (new StatementReader())->read("Datum;Text;Betrag\n".$rows, 'CHF');

        self::assertSame([-2000, 15000], $this->cents($statement));
        self::assertSame(1, $statement->unreadable);
    }

    #[TestWith(['RUECKLEITUNG Salsa RF18 VD/000000101|TESTAT00XXX AT769999970000000011|Lena Vogelsang'])]
    #[TestWith(['Rückleitung Salsa RF18'])]
    #[TestWith(['Salsa RF18 Rückbuchung FE/000000101|Lena Vogelsang'])]
    #[TestWith(['RETOURE Salsa RF18'])]
    #[TestWith(['SEPA RECALL Salsa RF18'])]
    #[TestWith(['Storno Salsa RF18'])]
    #[TestWith(['Rücklastschrift Salsa RF18'])]
    public function test_a_returned_payment_in_a_file_with_text_only_is_flagged(string $text): void
    {
        $own = 'AT319999910020003000';
        $statement = $this->read("$own;$text;15.01.2026;15.01.2026;-95,00;EUR\n$own;Miete Jänner;14.01.2026;14.01.2026;-60,00;EUR\n$own;Salsa;13.01.2026;13.01.2026;+95,00;EUR\n");

        self::assertSame([-9500, -6000, 9500], $this->cents($statement));
        self::assertSame([true, false, false], array_map(static fn (StatementLine $l): bool => $l->isReversal, $statement->lines));
        self::assertSame($text, $statement->lines[0]->text);
    }

    public function test_what_a_payer_writes_does_not_make_a_payment_a_return(): void
    {
        $statement = $this->read(self::HEADER."05.01.2026;A;Rückzahlung für Salsa;150,00;EUR\n05.01.2026;B;Kurs statt Storno;150,00;EUR\n");
        self::assertSame([false, false], array_map(static fn (StatementLine $l): bool => $l->isReversal, $statement->lines));

        $withKind = $this->read("Datum;Buchungsart;Name;Verwendungszweck;Betrag;Währung\n05.01.2026;Gutschrift;A;Storno Salsa;150,00;EUR\n05.01.2026;Rücküberweisung;B;x;150,00;EUR\n");
        self::assertSame([false, true], array_map(static fn (StatementLine $l): bool => $l->isReversal, $withKind->lines));
    }

    public function test_rows_that_only_explain_a_booking_belong_to_it(): void
    {
        $statement = $this->read("Buchungsdatum;Beschreibung 1;Währung;Transaktions-Nr.;Einzelbetrag;Belastung;Gutschrift;Saldo\n"
            ."05.01.2026;Zahlung Ausland;CHF;T1;;20.00;;980.00\n05.01.2026;Spesen;CHF;T1;;;;\n04.01.2026;Anna;CHF;T2;;;150.00;1000.00\n");

        self::assertSame([-2000, 15000], $this->cents($statement));
        self::assertSame(0, $statement->unreadable);
        self::assertStringContainsString('Spesen', $statement->lines[0]->text);
    }

    public function test_more_columns_than_names_refuse_when_credit_and_debit_could_be_swapped(): void
    {
        $this->assertRefused("Datum;Text Info;Belastung CHF;Gutschrift CHF\n05.01.2026;a;b;20.00;;x\n04.01.2026;a;b;30.00;;x\n");
    }

    /**
     * @return iterable<string, array{string, ?string, list<?string>}> file, account, other party's IBAN by line
     */
    public static function accounts(): iterable
    {
        $own = self::OWN;
        $anna = self::PAYER;
        $eva = 'DE14999000107000000012';
        $payer = "Datum;Name;Auftraggeber IBAN;Text;Betrag;Währung\n";
        $pair = "Datum;Auftraggeber;Auftraggeber IBAN;Empfänger;Empfänger IBAN;Text;Betrag;Währung\n";
        $in = "05.01.2026;Anna;$anna;Studio;$own;Salsa;95,00;EUR\n";

        yield 'payer column with a return' => [$payer."05.01.2026;Anna;$anna;Salsa;95,00;EUR\n06.01.2026;Eva;$eva;Salsa;95,00;EUR\n07.01.2026;Anna;$anna;Rückleitung;-95,00;EUR\n", null, [$anna, $eva, null]];
        yield 'payer column with only a return' => [$payer."07.01.2026;Anna;$anna;Rückleitung;-95,00;EUR\n", null, [null]];
        yield 'payer column below the own account' => ["Konto;$own\n\n".$payer."05.01.2026;Anna;$anna;Salsa;95,00;EUR\n07.01.2026;Anna;$anna;Rückleitung;-95,00;EUR\n", $own, [$anna, $anna]];
        yield 'payee column with a refund' => ["Datum;Name;Empfänger IBAN;Text;Betrag;Währung\n05.01.2026;Anna;$anna;x;-95,00;EUR\n07.01.2026;Anna;$anna;Rücküberweisung;95,00;EUR\n", null, [$anna, null]];

        yield 'pair, return with the roles of the original' => [$pair.$in."06.01.2026;Eva;$eva;Studio;$own;Salsa;95,00;EUR\n07.01.2026;Anna;$anna;Studio;$own;Rückleitung;-95,00;EUR\n", $own, [$anna, $eva, $anna]];
        yield 'pair, return with its own roles' => [$pair.$in."07.01.2026;Studio;$own;Anna;$anna;Rückleitung;-95,00;EUR\n", $own, [$anna, $anna]];
        yield 'pair, one payer whose return leaves it open' => [$pair.$in."07.01.2026;Anna;$anna;Studio;$own;Rückleitung;-95,00;EUR\n", null, [$anna, null]];
        yield 'pair, one payment' => [$pair.$in, null, [$anna]];
        yield 'pair, one payer for two accounts of ours' => [$pair.$in."06.01.2026;Anna;$anna;Studio;AT319999910020003000;Tango;95,00;EUR\n", null, [$anna, $anna]];
        yield 'pair, without the accounts for a card' => [$pair.$in."06.01.2026;Eva;$eva;Studio;$own;Salsa;95,00;EUR\n07.01.2026;;;Shop;;x;-20,00;EUR\n", $own, [$anna, $eva, null]];

        $left = "IBAN;Datum;Text;Betrag;Währung%s\n$own;05.01.2026;Salsa;95,00;EUR%s\n$own;07.01.2026;x;-20,00;EUR%s\n";
        yield 'the same in every row, next to partners' => [\sprintf($left, ';Gegenkonto', ";$anna", ";$eva"), $own, [$anna, $eva]];
        yield 'the same in every row, next to accounts under an unknown name' => [\sprintf($left, ';Number', ";$anna", ";$eva"), $own, [$anna, $eva]];
        yield 'the same in every row, alone' => [\sprintf($left, '', '', ''), null, [null, null]];
        yield 'different ones left of the date' => ["Name;IBAN;Datum;Text;Betrag;Währung\nAnna;$anna;05.01.2026;Salsa;95,00;EUR\nEva;$eva;07.01.2026;x;-95,00;EUR\n", null, [$anna, $eva]];
        yield 'one payer left of the date' => ["Name;IBAN;Datum;Text;Betrag;Währung\nAnna;$anna;05.01.2026;Salsa;95,00;EUR\nAnna;$anna;07.01.2026;x;95,00;EUR\n", null, [$anna, $anna]];
        yield 'one payer right of the date' => ["Datum;Name;IBAN;Text;Betrag;Währung\n05.01.2026;Anna;$anna;Salsa;95,00;EUR\n07.01.2026;Anna;$anna;x;-95,00;EUR\n", null, [$anna, $anna]];
        yield 'our own right of the date, without names' => ["Datum;IBAN;Text;Betrag;Währung\n05.01.2026;$own;Salsa;95,00;EUR\n07.01.2026;$own;x;95,00;EUR\n", null, [null, null]];
        yield 'filter above the table' => ["Auftraggeber;$anna\n\n".self::HEADER."05.01.2026;Anna;x;95,00;EUR\n", null, [null]];
    }

    /**
     * @param list<?string> $others
     */
    #[DataProvider('accounts')]
    public function test_only_our_own_account_is_the_statements(string $bytes, ?string $account, array $others): void
    {
        $statement = $this->read($bytes);

        self::assertSame($account, $statement->accountIban);
        self::assertSame($others, array_map(static fn (StatementLine $l): ?string => $l->payerIban, $statement->lines));
        self::assertSame(0, $statement->unreadable);
    }

    public function test_a_file_saved_by_excel(): void
    {
        // Dates in another notation, a long number as a power of ten, whole rows in quotes.
        $statement = $this->read(
            "Buchungstag;Text;Referenz;Transaktions-Nr.;Betrag;Währung\n5/1/2026;a;1,23E+26;1,23E+26;150;EUR\n25/1/2026;b;1,23E+26;1,23E+26;-20;EUR\n",
        );
        self::assertSame(['2026-01-05 15000 EUR', '2026-01-25 -2000 EUR'], $this->summary($statement));
        self::assertNull($statement->lines[0]->bankReference);

        $wrapped = $this->read("\"Datum,Text,\"\"Betrag\"\",Währung\"\n\"05.01.2026,\"\"Salsa, Mo\"\",\"\"150,00\"\",EUR\"\n");
        self::assertSame(['2026-01-05 15000 EUR'], $this->summary($wrapped));
    }

    public function test_an_open_quote_does_not_swallow_payments_silently(): void
    {
        $statement = $this->read(self::HEADER."04.01.2026;Z;x;10,00;EUR\n05.01.2026;A;\"offen;150,00;EUR\n05.01.2026;B;x;20,00;EUR\n05.01.2026;C;x;30,00;EUR\n");

        self::assertSame([1000], $this->cents($statement));
        self::assertGreaterThan(1, $statement->unreadable);
        $this->assertRefused(self::HEADER."05.01.2026;A;\"offen;150,00;EUR\n05.01.2026;B;x;20,00;EUR\n");
    }

    public function test_a_shifted_row_is_unreadable(): void
    {
        $statement = $this->read(self::HEADER."05.01.2026;A;Salsa; Mo;150,00;EUR\n05.01.2026;B;x;20,00;EUR\n05.01.2026;C;x;20,00;EUR\n");

        self::assertSame([2000, 2000], $this->cents($statement));
        self::assertSame(1, $statement->unreadable);
    }

    public function test_several_accounts_in_one_file(): void
    {
        $header = "\"Buchungstag\";\"Vorgang\";\"Buchungstext\";\"Umsatz in EUR\";\n";
        $statement = $this->read("\"Umsätze Girokonto\";\n$header\"05.01.2026\";\"Übertrag\";\"a\";\"150,00\";\n\"Alter Kontostand\";\"1.000,00 EUR\";\n\n"
            ."\"Umsätze Tagesgeld\";\n$header\"offen\";\"x\";\"b\";\"10,00\";\n\"06.01.2026\";\"x\";\"c\";\"-20,00\";\n");

        self::assertSame(['2026-01-05 15000 EUR', '2026-01-06 -2000 EUR'], $this->summary($statement));
        self::assertSame(0, $statement->unreadable);
    }

    public function test_a_statement_without_bookings_is_empty(): void
    {
        $statement = $this->read('Konto:;"'.self::OWN."\"\n\n".self::HEADER);

        self::assertSame([], $statement->lines);
        self::assertSame(self::OWN, $statement->accountIban);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'photo' => ["\xFF\xD8\xFF\xE0\x00\x10JFIF\x00".random_bytes(2000)];
        yield 'png' => ["\x89PNG\r\n\x1A\n\0\0\0\rIHDR".random_bytes(2000)];
        yield 'pdf' => ["%PDF-1.7\n1 0 obj\n<</Type/Catalog>>\nendobj\n"];
        yield 'old excel' => ["\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 500)];
        yield 'letter' => ["Liebe Anna\n\nHier ist mein Kontoauszug, danke.\n"];
        yield 'address list' => ["Name;Geburtsdatum;Ort\nAnna;01.02.1990;Bern\nEva;03.04.1991;Basel\n"];
        yield 'no amount column' => ["Datum;Name;Text\n05.01.2026;Anna;Salsa\n"];
        yield 'no currency' => ["Datum;Text;Betrag\n05.01.2026;Salsa;150,00\n"];
        yield 'no amounts' => [self::HEADER."05.01.2026;A;x;Mai 12;EUR\n"];
        yield 'mt940' => [":20:STARTUMSE\n:25:10050000/12345\n:60F:C260101EUR1000,00\n:61:2601050105CR150,00N051NONREF\n"];
        yield 'numbers without a header' => ["1;2,00;3,00\n4;5,00;6,00\n"];
        yield 'two amounts without a header' => ["05.01.2026;a;150,00;20,00;EUR\n06.01.2026;b;150,00;30,00;EUR\n"];
    }

    #[DataProvider('refused')]
    public function test_a_file_that_is_no_statement_is_refused(string $bytes): void
    {
        $this->assertRefused($bytes);
    }

    public function test_50000_rows_are_read_in_seconds(): void
    {
        $rows = self::HEADER;
        for ($i = 0; $i < 50_000; ++$i) {
            $rows .= '05.01.2026;Anna Muster '.$i.';Tanzkurs Salsa am Montag, bitte Quittung RF18TH000000'.\sprintf('%06d', $i).";150,00;EUR\n";
        }

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $started = hrtime(true);
        self::assertCount(50_000, $this->read($rows)->lines);
        self::assertLessThan(10, (hrtime(true) - $started) / 1e9);
        self::assertLessThan(150_000_000, memory_get_peak_usage() - $before);
    }

    public function test_a_file_of_nothing_but_lines_is_refused(): void
    {
        try {
            $this->read(self::HEADER.str_repeat("\n", 5_000_000));
            self::fail('The file was read.');
        } catch (UnreadableStatement $e) {
            self::assertSame(UnreadableStatement::TOO_LARGE, $e->reason);
        }
    }

    private function read(string $bytes): ParsedStatement
    {
        return (new StatementReader())->read($bytes);
    }

    private function assertRefused(string $bytes): void
    {
        try {
            $statement = $this->read($bytes);
        } catch (UnreadableStatement $e) {
            self::assertSame(UnreadableStatement::UNKNOWN_FORMAT, $e->reason);

            return;
        }
        self::fail('Read as '.$statement->format.': '.implode(', ', $this->summary($statement)));
    }

    /**
     * @return list<int>
     */
    private function cents(ParsedStatement $statement): array
    {
        return array_map(static fn (StatementLine $line): int => $line->amount, $statement->lines);
    }

    /**
     * @return list<string>
     */
    private function summary(ParsedStatement $statement): array
    {
        return array_map(static fn (StatementLine $line): string => $line->bookedOn->format('Y-m-d').' '.$line->amount.' '.$line->currency, $statement->lines);
    }
}
