<?php

declare(strict_types=1);

namespace App\Payments\Form;

/**
 * A price as people type it ("180", "180.00", "180,00", "180.-", "CHF 180") and as cents. Anything
 * that could mean two amounts ("1,200", "1.800") is refused, not guessed.
 */
final class Price
{
    /** 5000.00: far above any pass, so a forgotten decimal point is noticed. */
    public const MAX_CENTS = 500_000;

    public static function cents(string $typed): ?int
    {
        $bare = preg_replace('/^(?:CHF|EUR|Fr\.?|€)|(?:CHF|EUR|Fr\.?|€)$/ui', '', preg_replace('/[\s\x{00A0}\x{202F}\'’]+/u', '', $typed) ?? '') ?? '';
        if (1 !== preg_match('/^(\d{1,5})(?:[.,](?:(\d{1,2})|[-–—]{1,2}))?$/u', $bare, $parts)) {
            return null;
        }
        $cents = 100 * (int) $parts[1] + (int) str_pad($parts[2] ?? '', 2, '0');

        return $cents > 0 && $cents <= self::MAX_CENTS ? $cents : null;
    }

    public static function typed(int $cents): string
    {
        return \sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
