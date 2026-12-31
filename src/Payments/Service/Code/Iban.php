<?php

declare(strict_types=1);

namespace App\Payments\Service\Code;

/**
 * Accounts in the SEPA area, which includes Switzerland and Liechtenstein. An IBAN from elsewhere is
 * refused: neither the QR-bill nor the GiroCode can ask for a payment to it.
 */
final class Iban
{
    /** The domestic part (BBAN) by country: SWIFT IBAN Registry, release 101, SEPA countries only. */
    private const BBAN = [
        'AD' => '\d{8}[A-Z\d]{12}',
        'AL' => '\d{8}[A-Z\d]{16}',
        'AT' => '\d{16}',
        'BE' => '\d{12}',
        'BG' => '[A-Z]{4}\d{6}[A-Z\d]{8}',
        'CH' => '\d{5}[A-Z\d]{12}',
        'CY' => '\d{8}[A-Z\d]{16}',
        'CZ' => '\d{20}',
        'DE' => '\d{18}',
        'DK' => '\d{14}',
        'EE' => '\d{16}',
        'ES' => '\d{20}',
        'FI' => '\d{14}',
        'FR' => '\d{10}[A-Z\d]{11}\d{2}',
        'GB' => '[A-Z]{4}\d{14}',
        'GI' => '[A-Z]{4}[A-Z\d]{15}',
        'GR' => '\d{7}[A-Z\d]{16}',
        'HR' => '\d{17}',
        'HU' => '\d{24}',
        'IE' => '[A-Z]{4}\d{14}',
        'IS' => '\d{22}',
        'IT' => '[A-Z]\d{10}[A-Z\d]{12}',
        'LI' => '\d{5}[A-Z\d]{12}',
        'LT' => '\d{16}',
        'LU' => '\d{3}[A-Z\d]{13}',
        'LV' => '[A-Z]{4}[A-Z\d]{13}',
        'MC' => '\d{10}[A-Z\d]{11}\d{2}',
        'MD' => '[A-Z\d]{20}',
        'ME' => '\d{18}',
        'MK' => '\d{3}[A-Z\d]{10}\d{2}',
        'MT' => '[A-Z]{4}\d{5}[A-Z\d]{18}',
        'NL' => '[A-Z]{4}\d{10}',
        'NO' => '\d{11}',
        'PL' => '\d{24}',
        'PT' => '\d{21}',
        'RO' => '[A-Z]{4}[A-Z\d]{16}',
        'RS' => '\d{18}',
        'SE' => '\d{20}',
        'SI' => '\d{15}',
        'SK' => '\d{20}',
        'SM' => '[A-Z]\d{10}[A-Z\d]{12}',
        'VA' => '\d{18}',
    ];

    /**
     * The electronic format (upper case, no spaces) of a valid IBAN; null when it is not one.
     */
    public static function normalise(string $input): ?string
    {
        // Spaces of every kind, invisible characters from a copied PDF, and the usual separators.
        $iban = strtoupper((string) preg_replace('/[\s\p{Z}\p{C}.\-]+/u', '', $input));
        $iban = (string) preg_replace('/^IBAN:?/', '', $iban);

        $bban = self::BBAN[substr($iban, 0, 2)] ?? null;
        if (null === $bban || 1 !== preg_match('/^[A-Z]{2}\d{2}'.$bban.'$/D', $iban)) {
            return null;
        }

        return Mod97::isValid($iban) ? $iban : null;
    }

    /** A Swiss or Liechtenstein QR-IBAN (institution id 30000-31999). */
    public static function isQrIban(string $iban): bool
    {
        $iban = self::normalise($iban);
        if (null === $iban || !self::isSwiss($iban)) {
            return false;
        }

        $institution = (int) substr($iban, 4, 5);

        return $institution >= 30000 && $institution <= 31999;
    }

    /**
     * An account in Switzerland or Liechtenstein: it gets a QR-bill, every other one a GiroCode.
     *
     * @param string $iban electronic format
     */
    public static function isSwiss(string $iban): bool
    {
        return \in_array(substr($iban, 0, 2), ['CH', 'LI'], true);
    }

    /** Groups of four. */
    public static function format(string $iban): string
    {
        return implode(' ', str_split(self::normalise($iban) ?? $iban, 4));
    }
}
