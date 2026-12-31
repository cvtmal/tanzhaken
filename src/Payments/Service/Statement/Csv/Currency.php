<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

final class Currency
{
    public const CODES = 'CHF|EUR|USD|GBP|SEK|NOK|DKK|PLN|CZK|HUF|RON|BGN|HRK|JPY|CAD|AUD|NZD|TRY|ZAR|SGD|HKD|THB|AED|ILS|ISK|MXN|BRL|INR|CNY';

    /**
     * The one currency a text names, as a code or as the euro sign.
     */
    public static function find(string $text): ?string
    {
        preg_match_all('/(?<![A-Za-z0-9])(?:'.self::CODES.')(?![A-Za-z0-9])|€/u', $text, $matches);
        $codes = array_values(array_unique(str_replace('€', 'EUR', $matches[0])));

        return 1 === \count($codes) ? $codes[0] : null;
    }

    /**
     * The currencies of our countries and their neighbours that a text mentions, in codes or words.
     *
     * @return list<string>
     */
    public static function namedIn(string $text): array
    {
        preg_match_all('/(?<![A-Za-z0-9])(?:CHF|EUR|USD|GBP|Euros?|SFr|Schweizer Franken)(?![A-Za-z0-9])|€|(?<=\d)(?:CHF|EUR|USD|GBP)(?![A-Za-z0-9])|(?<![A-Za-z0-9])(?:CHF|EUR|USD|GBP)(?=\d)/u', $text, $matches);

        return array_values(array_unique(array_map(self::code(...), $matches[0])));
    }

    /**
     * Amounts in a text with the currency written next to them.
     *
     * @return list<array{string, string}> currency and number
     */
    public static function amountsIn(string $text): array
    {
        $currency = '(CHF|EUR|USD|GBP|Euros?|SFr\.?|€)';
        $number = '(\d[\d.,\'’]*\d|\d)';
        $found = [];
        preg_match_all("/$currency ?$number/u", $text, $matches, \PREG_SET_ORDER);
        foreach ($matches as $match) {
            $found[] = [self::code($match[1]), $match[2]];
        }
        preg_match_all("/$number ?$currency/u", $text, $matches, \PREG_SET_ORDER);
        foreach ($matches as $match) {
            $found[] = [self::code($match[2]), $match[1]];
        }

        return $found;
    }

    private static function code(string $name): string
    {
        return match ($name) {
            '€', 'Euro', 'Euros' => 'EUR',
            'SFr', 'SFr.', 'Schweizer Franken' => 'CHF',
            default => $name,
        };
    }

    public static function isCode(string $cell): bool
    {
        return 1 === preg_match('/^(?:'.self::CODES.')$/D', $cell);
    }

    public static function strip(string $text): string
    {
        return (string) preg_replace('/(?<![A-Za-z0-9])(?:(?:in|en) )?(?:'.self::CODES.'|Euro)(?![A-Za-z0-9])|(?:(?:in|en) )?€/u', '', $text);
    }

    /**
     * What an account at a bank of this country is kept in when the file does not say it anywhere.
     */
    public static function ofAccount(string $iban): ?string
    {
        return match (substr($iban, 0, 2)) {
            'CH', 'LI' => 'CHF',
            'DE', 'AT' => 'EUR',
            default => null,
        };
    }
}
