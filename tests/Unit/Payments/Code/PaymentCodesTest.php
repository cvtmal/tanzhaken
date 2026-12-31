<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payments\Code;

use App\Payments\Service\Code\CodeScheme;
use App\Payments\Service\Code\PaymentCode;
use App\Payments\Service\Code\References;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PaymentCodesTest extends TestCase
{
    public function test_a_swiss_account_gets_a_qr_bill_with_a_creditor_reference(): void
    {
        $code = PaymentRequests::code();

        self::assertSame(CodeScheme::SwissQrBill, $code->scheme);
        self::assertSame(
            "SPC\n0200\n1\nCH5800791123000889012\nS\nTanzschule Müller GmbH\nBahnhofstrasse\n12a\n8004\nZürich\nCH\n"
            ."\n\n\n\n\n\n\n220.00\nCHF\n\n\n\n\n\n\n\nSCOR\nRF59TH123456789012\nSalsa für Anfänger, Anna M.\nEPD",
            $code->payload,
        );
        self::assertSame('Tanzschule Müller GmbH', $code->holder);
        self::assertSame('8004 Zürich', $code->holderPlace);
        self::assertSame('RF59TH123456789012', $code->reference);
        self::assertSame('RF59 TH12 3456 7890 12', $code->formattedReference);
        self::assertSame('Salsa für Anfänger, Anna M.', $code->message);
        self::assertSame([22000, 'CHF'], [$code->amount, $code->currency]);
    }

    public function test_a_qr_iban_gets_a_qr_reference(): void
    {
        $code = PaymentRequests::code(iban: PaymentRequests::CH_QR_IBAN, street: '', houseNumber: '', postalCode: 'CH-8004', amount: 5);

        self::assertSame(
            "SPC\n0200\n1\nCH4431999123000889012\nS\nTanzschule Müller GmbH\n\n\n8004\nZürich\nCH\n"
            ."\n\n\n\n\n\n\n0.05\nCHF\n\n\n\n\n\n\n\nQRR\n000000291729171234567890121\nSalsa für Anfänger, Anna M.\nEPD",
            $code->payload,
        );
        self::assertSame('00 00002 91729 17123 45678 90121', $code->formattedReference);
        self::assertSame('8004 Zürich', $code->holderPlace);
    }

    #[TestWith([PaymentRequests::CH_IBAN])]
    #[TestWith([PaymentRequests::LI_IBAN])]
    public function test_a_swiss_account_may_ask_for_euros(string $iban): void
    {
        $lines = explode("\n", PaymentRequests::code(iban: $iban, currency: 'EUR')->payload);

        self::assertSame(['220.00', 'EUR'], \array_slice($lines, 18, 2));
        self::assertSame('SCOR', $lines[27]);
    }

    public function test_a_qr_iban_takes_francs_only(): void
    {
        $this->expectExceptionMessage('A QR-IBAN takes CHF only.');

        PaymentRequests::code(iban: PaymentRequests::CH_QR_IBAN, currency: 'EUR');
    }

    #[TestWith([PaymentRequests::DE_IBAN])]
    #[TestWith([PaymentRequests::AT_IBAN])]
    public function test_a_german_or_austrian_account_gets_a_giro_code(string $iban): void
    {
        $code = PaymentRequests::code(iban: $iban, currency: 'EUR', amount: 12000);

        self::assertSame(CodeScheme::GiroCode, $code->scheme);
        self::assertSame(
            "BCD\n002\n1\nSCT\n\nTanzschule Mueller GmbH\n$iban\nEUR120.00\n\n\nRF59TH123456789012 Salsa fuer Anfaenger, Anna M.",
            $code->payload,
        );
        self::assertSame('Tanzschule Müller GmbH', $code->holder);
        self::assertSame('RF59TH123456789012', $code->reference);
        self::assertSame('RF59TH123456789012 Salsa fuer Anfaenger, Anna M.', $code->message);
        self::assertNull($code->holderPlace);
    }

    #[TestWith(['Tango & Übung – „ÜBER“ 30 €', 'Tango + Uebung - UEBER 30 EUR'])]
    #[TestWith(['//Fox//Trot_2; x@y', 'Fox/Trot-2, x(at)y'])]
    #[TestWith(["Été\u{301} d’Œuvre\n💃🏽 Łódź", "Ete d'OEuvre Lodz"])]
    public function test_the_giro_code_text_is_plain_ascii(string $courseName, string $expected): void
    {
        $code = PaymentRequests::code(iban: PaymentRequests::DE_IBAN, currency: 'EUR', courseName: $courseName);

        self::assertSame("RF59TH123456789012 $expected, Anna M.", $code->message);
    }

    #[TestWith(['Lindy–Hop „Été“ 5 € 💃🏽 ü', 'Lindy-Hop "Été" 5 € ü'])]
    #[TestWith(["u\u{308}ber\u{A0}\u{AD}all\r\nȘi Ấn", 'über all Și An'])]
    #[TestWith(['Why? 💃', 'Why?'])]
    public function test_the_qr_bill_text_keeps_the_permitted_characters(string $courseName, string $expected): void
    {
        self::assertSame($expected.', Anna M.', PaymentRequests::code(courseName: $courseName)->message);
    }

    public function test_a_long_course_name_gives_way_to_the_student(): void
    {
        $swiss = PaymentRequests::code(courseName: str_repeat('Ü', 120), studentLabel: str_repeat('ö', 120));
        self::assertSame(str_repeat('Ü', 78).', '.str_repeat('ö', 60), $swiss->message);

        $giro = PaymentRequests::code(iban: PaymentRequests::AT_IBAN, currency: 'EUR', courseName: str_repeat('Ü', 120));
        self::assertSame(140, \strlen($giro->message));
        self::assertStringEndsWith('UE, Anna M.', $giro->message);
    }

    public function test_texts_without_a_usable_character_are_left_out(): void
    {
        self::assertSame('', PaymentRequests::code(courseName: '💃', studentLabel: '🕺')->message);
        self::assertSame('RF59TH123456789012', PaymentRequests::code(iban: PaymentRequests::DE_IBAN, currency: 'EUR', courseName: '💃', studentLabel: '🕺')->message);
    }

    /**
     * @param \Closure(): PaymentCode $build
     */
    #[DataProvider('impossible')]
    public function test_it_refuses_what_neither_code_can_ask_for(\Closure $build): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $build();
    }

    /**
     * @return iterable<string, array{\Closure(): PaymentCode}>
     */
    public static function impossible(): iterable
    {
        yield 'francs to a German account' => [static fn (): PaymentCode => PaymentRequests::code(iban: PaymentRequests::DE_IBAN, currency: 'CHF')];
        yield 'dollars to a Swiss account' => [static fn (): PaymentCode => PaymentRequests::code(currency: 'USD')];
        yield 'an invalid IBAN' => [static fn (): PaymentCode => PaymentRequests::code(iban: 'CH5800791123000889013')];
        yield 'nothing to pay' => [static fn (): PaymentCode => PaymentRequests::code(amount: 0)];
        yield 'too much' => [static fn (): PaymentCode => PaymentRequests::code(amount: 100_000_000_000)];
        yield 'a holder without a name' => [static fn (): PaymentCode => PaymentRequests::code(holder: '💃')];
        yield 'a holder without a town' => [static fn (): PaymentCode => PaymentRequests::code(town: ' ')];
    }

    public function test_every_random_request_keeps_the_limits(): void
    {
        $seen = [];
        foreach (PaymentRequests::random(500, 2026) as $i => $code) {
            $lines = explode("\n", $code->payload);
            $context = "#$i\n".$code->payload;

            self::assertTrue(mb_check_encoding($code->payload, 'UTF-8'), $context);
            self::assertStringNotContainsString("\r", $code->payload, $context);
            foreach ($lines as $line) {
                self::assertSame(trim($line), $line, $context);
            }
            self::assertCount(1, References::find($code->reference), $context);

            if (CodeScheme::SwissQrBill === $code->scheme) {
                $seen[] = $lines[27].$lines[19];
                self::assertCount(31, $lines, $context);
                self::assertSame('EPD', $lines[30], $context);
                self::assertLessThanOrEqual(997, mb_strlen($code->payload), $context);
                self::assertSame(1, preg_match('/^[\x{20}-\x{7E}\x{A0}-\x{17F}\x{218}-\x{21B}\x{20AC}\n]+$/Du', $code->payload), $context);
                foreach ([5 => 70, 6 => 70, 7 => 16, 8 => 16, 9 => 35, 29 => 140] as $line => $max) {
                    self::assertLessThanOrEqual($max, mb_strlen($lines[$line]), $context);
                }
                foreach ([5, 8, 9, 10] as $required) {
                    self::assertNotSame('', $lines[$required], $context);
                }
                self::assertSame(1, preg_match('/^\d{1,9}\.\d\d$/D', $lines[18]), $context);
                self::assertSame(array_fill(0, 7, ''), \array_slice($lines, 11, 7), $context);
                self::assertSame(array_fill(0, 7, ''), \array_slice($lines, 20, 7), $context);
            } else {
                $seen[] = $code->scheme->value.substr($code->iban, 0, 2);
                self::assertCount(11, $lines, $context);
                self::assertLessThanOrEqual(331, \strlen($code->payload), $context);
                self::assertSame(1, preg_match("#^[A-Za-z0-9/\\-?:().,'+ \n]+$#D", $code->payload), $context);
                self::assertLessThanOrEqual(70, \strlen($lines[5]), $context);
                self::assertLessThanOrEqual(140, \strlen($lines[10]), $context);
                self::assertSame(1, preg_match('/^EUR\d{1,9}\.\d\d$/D', $lines[7]), $context);
                self::assertSame(References::find($code->reference), References::find($code->message), $context);
            }
        }

        $kinds = array_unique($seen);
        sort($kinds);
        self::assertSame(['QRRCHF', 'SCORCHF', 'SCOREUR', 'epcAT', 'epcDE'], $kinds);
    }
}
