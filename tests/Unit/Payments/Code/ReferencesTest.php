<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payments\Code;

use App\Payments\Service\Code\Mod97;
use App\Payments\Service\Code\References;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ReferencesTest extends TestCase
{
    private const NUMBER = '123456789012';
    private const RF = 'RF59TH123456789012';
    private const QRR = '000000291729171234567890121';

    /** Published examples: ISO 11649 / SIX guidelines. */
    #[TestWith(['RF18539007547034'])]
    #[TestWith(['RF18000000000539007547034'])]
    #[TestWith(['RF712348231'])]
    #[TestWith(['RF45G72UUR'])]
    public function test_the_mod_97_check_agrees_with_published_references(string $reference): void
    {
        self::assertTrue(Mod97::isValid($reference));
        self::assertFalse(Mod97::isValid(substr_replace($reference, '9' === $reference[-1] ? '8' : '9', -1)));
    }

    public function test_it_builds_both_references(): void
    {
        self::assertSame(self::RF, References::creditorReference(self::NUMBER));
        self::assertTrue(Mod97::isValid(self::RF));
        self::assertSame(self::QRR, References::qrReference(self::NUMBER));
        self::assertSame('RF59 TH12 3456 7890 12', References::format(self::RF));
        self::assertSame('00 00002 91729 17123 45678 90121', References::format(self::QRR));
    }

    /** The published references 210000000003139471430009017 and 000000000000000000000123457 hold under the same rule. */
    public function test_the_recursive_mod_10_check_agrees_with_published_references(): void
    {
        $mod10 = new \ReflectionMethod(References::class, 'mod10');

        self::assertSame(7, $mod10->invoke(null, '21000000000313947143000901'));
        self::assertSame(7, $mod10->invoke(null, '00000000000000000000012345'));
    }

    #[TestWith(['12345678901'])]
    #[TestWith(['1234567890123'])]
    #[TestWith(['12345678901a'])]
    #[TestWith(["123456789012\n"])]
    public function test_a_number_has_twelve_digits(string $number): void
    {
        $this->expectException(\InvalidArgumentException::class);

        References::creditorReference($number);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('texts')]
    public function test_it_finds_our_references_in_a_bank_text(string $text, array $expected): void
    {
        self::assertSame($expected, References::find($text));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function texts(): iterable
    {
        $hit = [self::NUMBER];
        $other = '000000000042';
        $otherRf = References::creditorReference($other);

        yield 'plain' => [self::RF, $hit];
        yield 'printed groups' => ['RF59 TH12 3456 7890 12 Salsa, Anna M.', $hit];
        yield 'glued on both sides' => ['SVWZ+RF59TH12 3456789012Salsa', $hit];
        yield 'glued to a word before' => ['VerwendungszweckRF59TH123456789012', $hit];
        yield 'capitals' => ['RF59TH123456789012SALSA MONTAG', $hit];
        yield 'lower case' => ['rf59th123456789012 salsa', $hit];
        yield 'line breaks inside' => ["R\nF59TH1234\r\n  5678901\n2", $hit];
        yield 'every character apart' => [implode(' ', str_split(self::RF)), $hit];
        yield 'punctuation' => ['RF59-TH12/3456.7890-12', $hit];
        yield 'no-break spaces' => ["RF59\u{A0}TH12\u{202F}3456\u{2009}7890 12", $hit];
        yield 'O for 0, l and I for 1' => ['RF59 TH I2 3456 789O l2', $hit];
        yield 'a digit glued behind (course "10er-Abo")' => ['RF59TH12345678901210er-Abo', $hit];
        yield 'Latin-1 bytes' => ["\xDCbung RF59TH123456789012 f\xFCr", $hit];
        yield 'two, one twice' => ["$otherRf + ".self::RF." + $otherRf", [$other, self::NUMBER]];
        yield 'a broken one before a good one' => ['RF59 TH12 34 '.self::RF, $hit];
        yield 'structured and unstructured' => [self::QRR.' '.self::RF, $hit];

        yield 'QRR' => [self::QRR, $hit];
        yield 'QRR as printed' => ['Ref. 00 00002 91729 17123 45678 90121', $hit];
        yield 'QRR glued to words' => ['QRR'.self::QRR.'Salsa', $hit];
        yield 'QRR broken over lines' => [substr(self::QRR, 0, 11)."\n".substr(self::QRR, 11), $hit];
        yield 'QRR behind an amount' => ['120.00 '.self::QRR.' 31.12.2026', $hit];
        yield 'QRR without its zeros' => ['291729171234567890121', $hit];
        yield 'QRR without some zeros' => ['CHF;0291729171234567890121;x', $hit];

        yield 'nothing' => ['', []];
        yield 'emoji only' => ['💃', []];
        yield 'RF: wrong check digits' => ['RF11TH123456789012', []];
        yield 'RF: transposed digits' => ['RF59TH123456780912', []];
        yield 'RF: one digit missing' => ['RF59TH12345678901', []];
        yield 'RF: one digit missing before a word with O' => ['RF59TH12345678901Olaf', []];
        yield 'RF: somebody else' => ['RF18539007547034 RF712348231', []];
        yield 'RF: only the number' => ['TH123456789012 123456789012', []];
        yield 'RF: a word between' => ['RF59 Theater 123456789012', []];
        yield 'QRR: wrong check digit' => ['000000291729171234567890122', []];
        yield 'QRR: somebody else' => ['210000000003139471430009017', []];
        yield 'QRR in a longer number' => ['1'.self::QRR, []];
        yield 'QRR before more digits' => [self::QRR.'5', []];
        yield 'short QRR in a longer number' => ['7291729171234567890121', []];
        yield 'short QRR in groups' => ['2 91729 17123 45678 90121', []];
        yield 'phone numbers, IBAN, dates' => ['+41 79 291 72 91, 0041792917291 CH93 0076 2011 6238 5295 7 DE89370400440532013000 31.12.2026 120.00', []];
    }

    public function test_every_reference_survives_random_layouts(): void
    {
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937(11649));
        $gaps = [' ', "\n", '-', '/', '.', "\r\n "];
        for ($i = 0; $i < 500; ++$i) {
            $number = \sprintf('%012d', $random->getInt(0, 999_999_999_999));
            foreach ([References::creditorReference($number), References::qrReference($number)] as $reference) {
                $text = '';
                foreach (str_split($reference) as $character) {
                    $text .= $character.(0 === $random->getInt(0, 4) ? $gaps[$random->getInt(0, 5)] : '');
                }
                self::assertSame([$number], References::find('EREF+NOTPROVIDED SVWZ+'.strtolower($text).'Tanz'), $text);
            }
            // Not our form: any other text of digits stays silent.
            $digits = '';
            for ($n = 0; $n < 60; ++$n) {
                $digits .= $random->getInt(0, 9).(0 === $random->getInt(0, 9) ? ' ' : '');
            }
            self::assertSame([], References::find($digits), $digits);
        }
    }

    public function test_one_wrong_digit_never_gives_a_number(): void
    {
        foreach ([self::RF, self::QRR] as $reference) {
            for ($i = 0; $i < \strlen($reference); ++$i) {
                for ($digit = 0; ctype_digit($reference[$i]) && $digit < 10; ++$digit) {
                    $typo = substr_replace($reference, (string) $digit, $i, 1);
                    self::assertSame($typo === $reference ? [self::NUMBER] : [], References::find($typo), $typo);
                }
            }
        }
    }
}
