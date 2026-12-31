<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payments\Code;

use App\Payments\Service\Code\Iban;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class IbanTest extends TestCase
{
    /** Examples of the SWIFT IBAN Registry and of the SIX guidelines. */
    #[TestWith(['CH93 0076 2011 6238 5295 7', 'CH9300762011623852957'])]
    #[TestWith(['ch44 3199 9123 0008 8901 2', 'CH4431999123000889012'])]
    #[TestWith(['LI21 0881 0000 2324 013A A', 'LI21088100002324013AA'])]
    #[TestWith(["IBAN: DE89\u{A0}3704 0044 0532 0130 00\n", 'DE89370400440532013000'])]
    #[TestWith(['AT61-1904-3002-3457-3201', 'AT611904300234573201'])]
    #[TestWith(['GB29NWBK60161331926819', 'GB29NWBK60161331926819'])]
    #[TestWith(['FR1420041010050500013M02606', 'FR1420041010050500013M02606'])]
    #[TestWith(['MT84MALT011000012345MTLCAST001S', 'MT84MALT011000012345MTLCAST001S'])]
    #[TestWith(['NO9386011117947', 'NO9386011117947'])]
    public function test_it_normalises_a_valid_iban(string $input, string $expected): void
    {
        self::assertSame($expected, Iban::normalise($input));
    }

    #[TestWith([''])]
    #[TestWith(['IBAN'])]
    #[TestWith(['CH9300762011623852958'], 'wrong check digit')]
    #[TestWith(['CH9300762011632852957'], 'transposed digits')]
    #[TestWith(['CH930076201162385295'], 'one short')]
    #[TestWith(['CH93007620116238529570'], 'one long')]
    #[TestWith(['DE8937040044053201300O'], 'a letter where the country has digits')]
    #[TestWith(['TR330006100519786457841326'], 'outside SEPA')]
    #[TestWith(['XX9300762011623852957'])]
    #[TestWith(["CH93\xE4"], 'not UTF-8')]
    public function test_it_refuses_anything_else(string $input): void
    {
        self::assertNull(Iban::normalise($input));
    }

    #[TestWith(['CH4431999123000889012', true])]
    #[TestWith(['CH44 3199 9123 0008 8901 2', true])]
    #[TestWith(['CH5800791123000889012', false])]
    #[TestWith(['DE89370400440532013000', false])]
    #[TestWith(['nonsense', false])]
    public function test_it_knows_a_qr_iban_by_its_institution(string $iban, bool $expected): void
    {
        self::assertSame($expected, Iban::isQrIban($iban));
    }

    public function test_it_formats_in_groups_of_four(): void
    {
        self::assertSame('CH93 0076 2011 6238 5295 7', Iban::format('CH9300762011623852957'));
    }
}
