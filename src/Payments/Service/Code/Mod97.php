<?php

declare(strict_types=1);

namespace App\Payments\Service\Code;

/**
 * ISO 7064 MOD 97-10, the check-digit system of both the IBAN (ISO 13616) and the creditor
 * reference (ISO 11649): the first four characters move to the end, A-Z count as 10-35.
 *
 * @internal
 */
final class Mod97
{
    /** Two check digits (02-98) for `$prefix` + ?? + `$body`, both upper-case alphanumeric. */
    public static function checkDigits(string $prefix, string $body): string
    {
        return \sprintf('%02d', 98 - self::remainder($body.$prefix.'00'));
    }

    /** @param string $code prefix (2) + check digits (2) + body */
    public static function isValid(string $code): bool
    {
        return self::checkDigits(substr($code, 0, 2), substr($code, 4)) === substr($code, 2, 2);
    }

    private static function remainder(string $characters): int
    {
        $remainder = 0;
        foreach (str_split($characters) as $character) {
            $value = (int) base_convert($character, 36, 10);
            $remainder = ($remainder * ($value > 9 ? 100 : 10) + $value) % 97;
        }

        return $remainder;
    }
}
