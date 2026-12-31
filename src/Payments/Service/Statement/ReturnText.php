<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement;

/**
 * Words for a booking that takes back or corrects another one.
 */
final class ReturnText
{
    /** Hardly anybody but a bank writes these. */
    private const CLEAR = 'storn(?:o|iert|ierung)|r(?:ü|ue)ck-?(?:lastschrift|leitung|buchung|(?:ü|ue)berweisung|weisung|ruf)|retouren?|recall|chargeback|contre-?passation|extourne';

    /** At the start of the bank's own column they mean the same. */
    private const KINDS = self::CLEAR.'|r(?:ü|ue)ck(?:gabe|zahlung)|korrektur|berichtigung|reversal|returned|return of|refund|retour|rimborso|riaccredito';

    /** The bank's name for the kind of booking. */
    public static function isKind(string $cell): bool
    {
        return 1 === preg_match('/^\W*(?:sepa[ -]?)?(?:'.self::KINDS.')/iu', $cell) || self::isNamedIn(mb_substr($cell, 0, 60));
    }

    /** Text that starts with a clear word, for where the payer may have written it. */
    public static function opens(string $text): bool
    {
        return 1 === preg_match('/^\W*(?:sepa[ -]?)?(?:'.self::CLEAR.')(?!\pL)/iu', $text);
    }

    /** A clear word anywhere: enough for money out, where only a review can come of it. */
    public static function isNamedIn(string $text): bool
    {
        return 1 === preg_match('/(?<!\pL)(?:sepa[ -]?)?(?:'.self::CLEAR.')(?!\pL)/iu', $text);
    }
}
