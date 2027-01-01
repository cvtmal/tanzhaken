<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

/**
 * Reads the amounts of one file. "1.234" means a thousand or a bit more than one, so the notation is
 * learned from every amount of the file first; what stays ambiguous is not read.
 */
final class Amounts
{
    /** @var array<string, true> decimal separators that some amount of the file proves */
    private array $decimals = [];

    /** Some amount is printed as "1'234.56". */
    public bool $hasApostrophe = false;

    /** Some amount is printed with its cents. */
    public bool $hasCents = false;

    public function observe(string $cell): void
    {
        $this->hasApostrophe = $this->hasApostrophe || (1 === preg_match('/\d[\'’‘`´]\d{3}/u', $cell) && self::looksLikeAmount($cell));
        $this->hasCents = $this->hasCents || self::hasCents($cell);
        $decimal = $this->decimal($this->digits($cell)[1] ?? '');
        if (null !== $decimal) {
            $this->decimals[$decimal] = true;
        }
    }

    public function hasDecimalComma(): bool
    {
        return isset($this->decimals[',']);
    }

    /**
     * Signed cents, or null when the cell is not an amount or not certainly this one.
     */
    public function parse(string $cell): ?int
    {
        $parts = $this->digits($cell);
        if (null === $parts) {
            return null;
        }
        [$sign, $digits] = $parts;

        if (!ctype_digit($digits)) {
            $decimal = $this->decimal($digits);
            if (null === $decimal) {
                // Only "1.234" or "1,234": the other amounts of the file decide.
                if (1 !== \count($this->decimals)) {
                    return null;
                }
                $decimal = (string) array_key_first($this->decimals);
            }
            $digits = str_replace('.' === $decimal ? ',' : '.', '', $digits);
            $digits = str_replace(',', '.', $digits);
        }
        if (!preg_match('/^(\d{0,12})(?:\.(\d{1,2})(0*))?$/D', $digits, $match) || (3 === \strlen(($match[2] ?? '').($match[3] ?? '')))) {
            return null;
        }

        return $sign * ((int) $match[1] * 100 + (int) str_pad($match[2] ?? '', 2, '0'));
    }

    public static function looksLikeAmount(string $cell): bool
    {
        return null !== (new self())->digits($cell);
    }

    /**
     * An amount printed with its cents, which a customer number or a year is not.
     */
    public static function hasCents(string $cell): bool
    {
        return self::looksLikeAmount($cell) && 1 === preg_match('/[.,](\d{2}|[-–—]{1,2})(?!\d)/u', $cell);
    }

    /**
     * The currency printed in the cell itself.
     */
    public static function currency(string $cell): ?string
    {
        return self::looksLikeAmount($cell) ? Currency::find($cell) : null;
    }

    /**
     * @return array{int, string}|null sign, and the digits with "." and "," only
     */
    private function digits(string $cell): ?array
    {
        $cell = str_replace(["\u{2212}", "\u{2013}", "\u{2014}"], '-', $cell);
        $cell = trim((string) preg_replace('/[\s\x{A0}\x{2009}\x{202F}]+/u', ' ', $cell));
        // Quickly out for text.
        if ('' === $cell || \strlen($cell) > 40 || !preg_match('/\d/', $cell)) {
            return null;
        }
        $cell = trim((string) preg_replace('/^([+-]?) ?(?:'.Currency::CODES.'|€|S?Fr\.?) ?(?=[\d+.,-])|(?<=[\d+.,-]) ?(?:'.Currency::CODES.'|€|S?Fr\.?)$/u', '$1', $cell));

        $signs = [];
        if (preg_match('/^(.*\d.*?) ?(S|H|CR|DR|CRDT|DBIT)$/D', $cell, $match)) {
            $signs[] = \in_array($match[2], ['H', 'CR', 'CRDT'], true) ? 1 : -1;
            $cell = $match[1];
        }
        // "120.-" and "120,--" are Swiss and German for no cents.
        $cell = (string) preg_replace('/(?<=\d)[.,] ?-{1,2}$/D', '', $cell);
        if (preg_match('/^([+-]) ?(.+)$/D', $cell, $match)) {
            $signs[] = '-' === $match[1] ? -1 : 1;
            $cell = $match[2];
        } elseif (preg_match('/^(.+?) ?([+-])$/D', $cell, $match)) {
            $signs[] = '-' === $match[2] ? -1 : 1;
            $cell = $match[1];
        }
        if (\count(array_unique($signs)) > 1) {
            return null;
        }

        if (preg_match('/^\d{1,3}(?:[\'’‘`´ ]\d{3})+(?:[.,]\d{1,2})?$/Du', $cell)) {
            $cell = (string) preg_replace('/[\'’‘`´ ]/u', '', $cell);
        }
        if (!preg_match('/^(\d+(?:[.,]\d+)?|\d{1,3}(?:\.\d{3})+(?:,\d+)?|\d{1,3}(?:,\d{3})+(?:\.\d+)?|[.,]\d{2})$/D', $cell)) {
            return null;
        }

        return [$signs[0] ?? 1, $cell];
    }

    /**
     * The decimal separator that this one number proves.
     */
    private function decimal(string $digits): ?string
    {
        $dots = substr_count($digits, '.');
        $commas = substr_count($digits, ',');
        if ($dots > 0 && $commas > 0) {
            return strrpos($digits, '.') > strrpos($digits, ',') ? '.' : ',';
        }
        if ($dots + $commas > 1) {
            return $dots > 0 ? ',' : '.';
        }
        if (0 === $dots + $commas) {
            return null;
        }
        $separator = $dots > 0 ? '.' : ',';
        $position = (int) strpos($digits, $separator);

        // Three digits after a separator that follows one to three digits could be thousands.
        return 3 === \strlen($digits) - $position - 1 && $position > 0 && $position < 4 && '0' !== $digits[0] ? null : $separator;
    }
}
