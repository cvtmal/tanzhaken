<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement;

/**
 * Words for a booking that takes back or corrects another one.
 */
final class ReturnText
{
    /** Hardly anybody but a bank writes these. */
    private const CLEAR = 'storn(?:o|iert|ierung)|r(?:ü|ue)ck-?(?:lastschrift|belastung|verg(?:ü|ue)tung|leitung|buchung|(?:ü|ue)berweisung|weisung|ruf)|retouren?(?:spesen|geb(?:ü|ue)hr)?|recall|chargeback|contre-?passation|extourne'
        .'|r-transaktion|r-transaction|r(?:ü|ue)ckl(?:ä|ae)ufer|r(?:ü|ue)ckabwicklung|irrl(?:ä|ae)ufer|fehlbuchung|gegenbuchung|unzustellbar|widerruf(?:en)?|ristorno|rejet'
        // Reasons that SEPA has for a return.
        .'|(?:AC0[146]|AC13|AG0[12]|AM0[45]|BE0[5-8]|CNOR|DNOR|FOCR|MD0[167]|MS0[23]|RC01|RR0[1-4]|SL01)(?=\W*$)';

    /** At the start of the bank's own column they mean the same. */
    private const KINDS = self::CLEAR.'|r(?:ü|ue)ck(?:gabe|zahlung|erstattung)|korrektur|berichtigung|reversal|returned|return of|refund|return|retour|zahlung retour|rappel|annulation|remboursement|rimborso|riaccredito|nicht ausgef(?:ü|ue)hrt';

    /** The bank's name for the kind of booking. */
    public static function isKind(string $cell): bool
    {
        return 1 === preg_match('/^(?:AC0[146]|AC13|AG0[12]|AM0[45]|BE0[5-8]|MD0[167]|MS0[23]|RC01|RR0[1-4]|SL01)(?![\pL\d])/', $cell) || 1 === preg_match('/^\W*(?:sepa[ -]?)?(?:'.self::KINDS.')/iu', $cell) || self::isNamedIn(mb_substr($cell, 0, 60));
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
