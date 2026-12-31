<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payments\Statement;

use App\Payments\Service\Statement\BankText;
use App\Payments\Service\Statement\StatementReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BankTextTest extends TestCase
{
    #[DataProvider('kinds')]
    public function test_the_kind_of_a_booking(string $text): void
    {
        self::assertTrue(BankText::isKind($text));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function kinds(): iterable
    {
        foreach ([
            'GUTSCHR. UEBERWEISUNG', 'GUTSCHR. UEBERW. DAUERAUFTR', 'GUTSCHRIFT', 'Überweisungsgutschr.', 'Dauerauftragsgutschr.', 'SEPA-Überweisungsgutschrift', 'Echtzeit-Gutschrift', 'Gutschrift QR-Rechnung',
            'Gutschrift aus Dauerauftrag', 'D Gut SEPA Überweisung', 'Zahlungseingang', 'Giroeingang', 'E-Banking Auftrag', 'Virement reçu', 'Bonifico a vostro favore', 'Payment received', '166 GUTSCHR. UEBERWEISUNG',
        ] as $text) {
            yield $text => [$text];
        }
    }

    #[DataProvider('others')]
    public function test_a_text_that_says_more(string $text): void
    {
        self::assertFalse(BankText::isKind($text));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function others(): iterable
    {
        foreach ([
            '', 'Post', 'Anna Gut', 'Gutschrift Anna Müller', 'Gutschrift Rechnung 180', 'LOHN GEHALT', 'Storno Gutschrift', 'Rücküberweisung', 'Gutschrift RF18 5390 0754 7034', 'Abo', 'Gutschrift Miete',
        ] as $text) {
            yield $text => [$text];
        }
    }

    public function test_the_column_of_the_bank_is_not_in_the_text(): void
    {
        $csv = "Buchungstag;Buchungstext;Verwendungszweck;Beguenstigter/Zahlungspflichtiger;Betrag;Waehrung\n"
            ."10.03.2026;GUTSCHR. UEBERWEISUNG;10er Abo Marie;Jörg Jäger;110,00;EUR\n"
            ."11.03.2026;LOHN GEHALT;März;Firma Muster;110,00;EUR\n"
            ."12.03.2026;Zahlung Marie;;Jörg Jäger;110,00;EUR\n";
        $texts = array_column((new StatementReader())->read($csv)->lines, 'text');

        self::assertSame(['10er Abo Marie', 'LOHN GEHALT März', 'Zahlung Marie'], $texts);
    }

    public function test_the_payer_behind_the_kind_of_a_booking(): void
    {
        $csv = "Datum;Text;Betrag EUR\n10.03.2026;\"DAUERAUFTRAGSGUTSCHR, Jörg Jäger, Lindenweg 4, 8000 Zürich, Abo Marie\";110,00\n";

        self::assertSame('Jörg Jäger', (new StatementReader())->read($csv)->lines[0]->payerName);
    }

    public function test_the_additional_information_of_an_entry(): void
    {
        $entry = static fn (string $information): string => '<Ntry><Amt Ccy="EUR">110.00</Amt><CdtDbtInd>CRDT</CdtDbtInd><Sts>BOOK</Sts><BookgDt><Dt>2026-03-10</Dt></BookgDt><NtryDtls><TxDtls>'
            .'<RmtInf><Ustrd>10er Abo Marie</Ustrd></RmtInf></TxDtls></NtryDtls><AddtlNtryInf>'.$information.'</AddtlNtryInf></Ntry>';
        $xml = '<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt><Stmt>'
            .$entry('GUTSCHR. UEBERWEISUNG').$entry('Gutschrift von Jörg Jäger').'</Stmt></BkToCstmrStmt></Document>';
        $texts = array_column((new StatementReader())->read($xml)->lines, 'text');

        self::assertSame(['10er Abo Marie', '10er Abo Marie Gutschrift von Jörg Jäger'], $texts);
    }
}
