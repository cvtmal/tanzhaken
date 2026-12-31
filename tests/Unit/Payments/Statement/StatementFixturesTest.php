<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payments\Statement;

use App\Payments\Service\Statement\StatementLine;
use App\Payments\Service\Statement\StatementReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One invented file per bank and format, laid out like the real exports. expected.json lists the booked
 * lines a person reads in each file, pending ones left out.
 *
 * @phpstan-type Line array{date: string, amount: int, currency: string, name?: string, iban?: string, remittance?: string, reference?: string, ultimate_debtor?: string, reversal?: bool}
 */
final class StatementFixturesTest extends TestCase
{
    private const DIR = __DIR__.'/../../../Fixtures/Payments/statements/';

    /**
     * @return iterable<string, array{string, string, ?string, list<Line>}>
     */
    public static function files(): iterable
    {
        $files = json_decode((string) file_get_contents(self::DIR.'expected.json'), true, flags: \JSON_THROW_ON_ERROR);
        foreach ($files as $name => ['format' => $format, 'account' => $account, 'lines' => $lines]) {
            yield $name => [$name, $format, $account, $lines];
        }
    }

    public function test_every_fixture_has_expected_values(): void
    {
        $files = array_map(basename(...), glob(self::DIR.'*.{csv,xml}', \GLOB_BRACE) ?: []);
        $expected = array_keys(iterator_to_array(self::files()));
        sort($files);
        sort($expected);

        self::assertSame($expected, $files);
    }

    /**
     * @param list<Line> $expected
     */
    #[DataProvider('files')]
    public function test_a_file_gives_exactly_its_booked_lines(string $file, string $format, ?string $account, array $expected): void
    {
        $statement = (new StatementReader())->read((string) file_get_contents(self::DIR.$file));

        self::assertSame($format, $statement->format);
        self::assertSame($account, $statement->accountIban);
        self::assertSame(0, $statement->unreadable);
        self::assertCount(\count($expected), $statement->lines);

        $lines = $statement->lines;
        foreach ($expected as $want) {
            $found = array_filter($lines, static fn (StatementLine $line): bool => $line->bookedOn->format('Y-m-d') === $want['date']
                && $line->amount === $want['amount']
                && $line->currency === $want['currency']
                && str_contains(self::squeeze($line->text), self::squeeze($want['reference'] ?? '')));
            $position = array_key_first($found);
            self::assertNotNull($position, json_encode($want, \JSON_THROW_ON_ERROR));
            $line = $found[$position];
            unset($lines[$position]);

            $all = self::squeeze($line->payerName.' '.$line->text);
            self::assertStringContainsString(self::squeeze($want['name'] ?? ''), $all);
            self::assertStringContainsString(self::squeeze($want['remittance'] ?? ''), $all);
            self::assertStringContainsString(self::squeeze($want['ultimate_debtor'] ?? ''), $all);
            if (isset($want['iban'])) {
                self::assertSame($want['iban'], $line->payerIban);
            }
            if (isset($want['name']) && null !== $line->payerName) {
                self::assertTrue(
                    str_contains(self::squeeze($line->payerName), self::squeeze($want['name']))
                    || str_contains(self::squeeze($want['name']), self::squeeze($line->payerName)),
                    $line->payerName,
                );
            }
            self::assertNotSame($account ?? '-', $line->payerIban);
            self::assertSame($want['reversal'] ?? false, $line->isReversal);
        }
    }

    private static function squeeze(string $text): string
    {
        return mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $text));
    }
}
