<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payments;

use App\Payments\Form\Price;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PriceTest extends TestCase
{
    /**
     * @return iterable<array{string, int|null}>
     */
    public static function typed(): iterable
    {
        foreach ([
            '180' => 18000, '180.00' => 18000, '180,00' => 18000, '180.5' => 18050, ' 180,05 ' => 18005, '180.-' => 18000, '180.–' => 18000,
            'CHF 180' => 18000, "180\u{A0}€" => 18000, 'Fr. 180.-' => 18000, "1'200.00" => 120000, '1’200' => 120000, '0.01' => 1, '5000' => 500000,
            '' => null, '0' => null, '0.00' => null, '-180' => null, '1,200' => null, '1.800' => null, '180.005' => null, '5000.01' => null, 'abc' => null, '18O' => null, '180 180.' => null,
        ] as $input => $cents) {
            yield (string) $input => [(string) $input, $cents];
        }
    }

    #[DataProvider('typed')]
    public function test_a_typed_price_is_read_or_refused_never_guessed(string $input, ?int $cents): void
    {
        self::assertSame($cents, Price::cents($input));
    }

    public function test_a_price_is_shown_with_two_decimals(): void
    {
        self::assertSame('180.05', Price::typed(18005));
        self::assertSame(18005, Price::cents(Price::typed(18005)));
    }
}
