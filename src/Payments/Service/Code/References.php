<?php

declare(strict_types=1);

namespace App\Payments\Service\Code;

/**
 * Our 12-digit reference number inside the two reference standards, and back.
 */
final class References
{
    /**
     * ISO 11649: `RF` + 2 check digits + `TH` + the 12 digits.
     */
    public static function creditorReference(string $number): string
    {
        throw new \LogicException('not built yet '.$number);
    }

    /**
     * Swiss QR reference: 27 digits with the recursive modulo 10 check digit; only valid with a QR-IBAN.
     */
    public static function qrReference(string $number): string
    {
        throw new \LogicException('not built yet '.$number);
    }

    /**
     * Every one of our reference numbers in a text, in order, without repeats. Spaces, line breaks,
     * punctuation and lower case inside a reference are tolerated; the check digits must be right.
     *
     * @return list<string> 12-digit numbers
     */
    public static function find(string $text): array
    {
        throw new \LogicException('not built yet '.$text);
    }
}
